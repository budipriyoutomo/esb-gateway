<?php

namespace App\Integrations\ESB\Clients;

use App\Integrations\ESB\Auth\TokenManager;
use App\Integrations\ESB\ErrorClassifier;
use App\Integrations\ESB\ErrorCode;
use App\Integrations\ESB\EsbConnectionResolver;
use App\Integrations\ESB\EsbContext;
use App\Integrations\ESB\EsbFamily;
use App\Integrations\ESB\Exceptions\EsbConfigurationException;
use App\Integrations\ESB\Exceptions\EsbConnectionException;
use App\Integrations\ESB\Exceptions\EsbException;
use App\Integrations\ESB\Exceptions\EsbMalformedResponseException;
use App\Integrations\ESB\Exceptions\EsbTimeoutException;
use App\Integrations\ESB\Exceptions\EsbUpstreamException;
use App\Integrations\ESB\Exceptions\EsbValidationException;
use App\Integrations\ESB\Responses\EsbEnvelope;
use App\Integrations\ESB\Responses\GroupsResponse;
use App\Models\IntegrationLog;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The single path from this application to the ERP ESB (ADR-006).
 *
 * Responsible for base URL resolution per family, bearer authentication,
 * timeouts, retry policy, error normalization, and recording each call. It
 * knows nothing about any particular ERP operation -- adapters built on top of
 * it own the request and response mapping.
 */
class EsbClient
{
    /**
     * Attempts for a retryable read: the first try plus two retries.
     */
    private const READ_ATTEMPTS = 3;

    /** Each body in a logged validation refusal is cut at this many bytes. */
    private const PAYLOAD_LOG_MAX_BYTES = 16 * 1024;

    /** Keys whose values never reach a logged payload, at any depth. */
    private const SECRET_KEY_PATTERN = '/pass(word)?|secret|token|authorization|api_?key|credential|pin$/i';

    public function __construct(
        private readonly Config $config,
        private readonly EsbConnectionResolver $connectionResolver,
        private readonly TokenManager $tokenManager,
        private readonly ErrorClassifier $errorClassifier,
    ) {}

    /**
     * @param  array<string, mixed>  $query
     */
    public function get(EsbFamily $family, string $path, array $query = [], string $operation = ''): EsbEnvelope
    {
        return $this->send('GET', $family, $path, $operation, $query);
    }

    /**
     * A GET whose documented success is a bare JSON array, not an envelope
     * (ADR-027) -- opted into per operation, never guessed. Its rows; a
     * body with a code is still classified by it, and anything else is
     * malformed.
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     *
     * @throws EsbException
     */
    public function getBareList(EsbFamily $family, string $path, array $query = [], string $operation = ''): array
    {
        return $this->send('GET', $family, $path, $operation, $query, bareList: true)->rows();
    }

    /**
     * @param  array<int|string, mixed>  $body  An object, or a list where the
     *                                          vendor documents an array body
     *                                          (OMS master writes, [ESB-048]).
     */
    public function post(EsbFamily $family, string $path, array $body = [], string $operation = ''): EsbEnvelope
    {
        return $this->send('POST', $family, $path, $operation, body: $body);
    }

    /**
     * A POST the vendor documents as a read ("Get…", "List…"), retried like
     * get(). Only for operations with no documented side effect; anything that
     * queues, exports, creates or authenticates uses post() (ADR-025).
     *
     * @param  array<string, mixed>  $body
     */
    public function postRead(EsbFamily $family, string $path, array $body = [], string $operation = ''): EsbEnvelope
    {
        return $this->send('POST', $family, $path, $operation, body: $body, read: true);
    }

    /**
     * A POST read of the POS host, whose documented answer is groups without
     * an envelope (ADR-047) -- opted into per operation, never guessed. The
     * groups, each holding a list under $groupKey.
     *
     * @param  array<string, mixed>  $body
     * @return list<array<string, mixed>>
     *
     * @throws EsbException
     */
    public function postReadGroups(EsbFamily $family, string $path, array $body, string $groupKey, string $operation = ''): array
    {
        return $this->send('POST', $family, $path, $operation, body: $body, read: true, groupKey: $groupKey)->rows();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function put(EsbFamily $family, string $path, array $body = [], string $operation = ''): EsbEnvelope
    {
        return $this->send('PUT', $family, $path, $operation, body: $body);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function patch(EsbFamily $family, string $path, array $body = [], string $operation = ''): EsbEnvelope
    {
        return $this->send('PATCH', $family, $path, $operation, body: $body);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function delete(EsbFamily $family, string $path, array $body = [], string $operation = ''): EsbEnvelope
    {
        return $this->send('DELETE', $family, $path, $operation, body: $body);
    }

    /**
     * Send one file as multipart/form-data, with the verb the vendor
     * documents (POST by default; some imports are PUT or PATCH).
     *
     * A write like any other non-GET: exactly one attempt. The contents are
     * never logged -- the integration log records metadata only.
     *
     * @param  'POST'|'PUT'|'PATCH'  $method
     *
     * @throws EsbException
     */
    public function upload(
        EsbFamily $family,
        string $path,
        string $field,
        string $contents,
        string $filename,
        string $operation = '',
        string $method = 'POST',
    ): EsbEnvelope {
        return $this->uploadFiles($family, $path, $field, [['contents' => $contents, 'filename' => $filename]], $method, $operation);
    }

    /**
     * Send several files under one multipart field, in one request (e.g.
     * supplier attachments). The same write rules as upload().
     *
     * @param  list<array{contents: string, filename: string}>  $files
     * @param  'POST'|'PUT'|'PATCH'  $method
     *
     * @throws EsbException
     */
    public function uploadFiles(
        EsbFamily $family,
        string $path,
        string $field,
        array $files,
        string $method = 'POST',
        string $operation = '',
    ): EsbEnvelope {
        return $this->send($method, $family, $path, $operation, files: array_map(
            static fn (array $file): array => ['name' => $field, 'contents' => $file['contents'], 'filename' => $file['filename']],
            $files,
        ));
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<int|string, mixed>  $body
     * @param  list<array{name: string, contents: string, filename: string}>  $files
     * @param  bool  $read  apply the read retry policy to a non-GET (ADR-025)
     * @param  bool  $bareList  accept a bare JSON array as success (ADR-027)
     * @param  string|null  $groupKey  accept groups holding this key (ADR-047)
     *
     * @throws EsbException
     */
    public function send(
        string $method,
        EsbFamily $family,
        string $path,
        string $operation = '',
        array $query = [],
        array $body = [],
        array $files = [],
        bool $read = false,
        bool $bareList = false,
        ?string $groupKey = null,
    ): EsbEnvelope {
        $method = strtoupper($method);

        $context = new EsbContext(
            correlationId: (string) Str::uuid(),
            operation: $operation !== '' ? $operation : strtolower($method).' '.$path,
            family: $family,
            method: $method,
            path: $path,
            connection: $this->connectionResolver->connection(),
        );

        $startedAt = now();
        $startedAtMicro = microtime(true);

        try {
            [$envelope, $attempts, $httpStatus] = $this->attempt($method, $family, $path, $query, $body, $files, $context, $read, $bareList, $groupKey);
        } catch (EsbException $exception) {
            $this->record(
                $exception->context->withTiming($this->elapsedMs($startedAtMicro)),
                $startedAt,
                outcome: $exception->kind(),
                esbCode: $exception->esbCode,
                safeErrorMessage: $exception->safeMessage(),
            );

            Log::warning('ESB call failed', $exception->toLogContext());

            throw $exception;
        }

        $this->record(
            $context->withTiming($this->elapsedMs($startedAtMicro), $httpStatus)->withRetryCount($attempts - 1),
            $startedAt,
            outcome: IntegrationLog::OUTCOME_SUCCESS,
            esbCode: $envelope->code,
        );

        return $envelope;
    }

    /**
     * Execute the request, applying the retry policy.
     *
     * @param  array<string, mixed>  $query
     * @param  array<int|string, mixed>  $body
     * @param  list<array{name: string, contents: string, filename: string}>  $files
     * @return array{EsbEnvelope, int, int|null}
     *
     * @throws EsbException
     */
    private function attempt(
        string $method,
        EsbFamily $family,
        string $path,
        array $query,
        array $body,
        array $files,
        EsbContext $context,
        bool $read = false,
        bool $bareList = false,
        ?string $groupKey = null,
    ): array {
        $isRead = $method === 'GET' || $read;

        // Writes get exactly one attempt. No idempotency key is documented for
        // any write operation, so a repeated write can create a duplicate ERP
        // document, and a timed-out write is in an unknown state
        // (docs/05-api-integration.md).
        $maxAttempts = $isRead ? self::READ_ATTEMPTS : 1;

        $attempt = 0;
        $reauthenticated = false;
        $lastException = null;

        while ($attempt < $maxAttempts) {
            $attempt++;

            try {
                $response = $this->dispatch($method, $family, $path, $query, $body, $files);
            } catch (EsbConfigurationException $misconfigured) {
                // Not a transport failure: no retry fixes it, and wrapping it
                // would report a disabled or undocumented family as an
                // upstream error.
                throw $misconfigured;
            } catch (Throwable $transportFailure) {
                $lastException = $this->normalizeTransportFailure(
                    $transportFailure,
                    $context->withRetryCount($attempt - 1),
                );

                if ($attempt < $maxAttempts) {
                    $this->backoff($attempt);

                    continue;
                }

                throw $lastException;
            }

            $attemptContext = $context->withRetryCount($attempt - 1)->withTiming(0, $response->status());

            $envelope = $this->parse($response, $attemptContext, $bareList, $groupKey);

            if ($envelope->isSuccessful()) {
                return [$envelope, $attempt, $response->status()];
            }

            $exception = $this->errorClassifier->classify($envelope, $attemptContext);

            // A rejected token may simply mean another process logged in with
            // the same credentials and invalidated our session (ADR-009).
            // Discard it and try once more with a freshly obtained token. Only
            // a login session can be renewed: a static token or a Basic
            // credential would be sent again unchanged, and its rejection says
            // nothing about the Core session (ADR-039).
            if ($exception->shouldInvalidateToken() && ! $reauthenticated) {
                $renewable = $this->tokenManager->forget($family);

                if ($renewable) {
                    $reauthenticated = true;
                    $maxAttempts = max($maxAttempts, $attempt + 1);

                    continue;
                }
            }

            // The vendor also answers EC03100001 for "Internal Server Error"
            // (docs/05-api-integration.md). With a 5xx it is a server failure,
            // not a refused token, so a read keeps its normal retry even when
            // the credential cannot be renewed. This decides only whether to
            // retry; the failure is still classified on its code.
            $serverFailure = $response->status() >= 500;

            if (($exception->isRetryable() || ($exception->shouldInvalidateToken() && $serverFailure))
                && $isRead && $attempt < $maxAttempts) {
                $this->backoff($attempt);

                continue;
            }

            if ($exception instanceof EsbValidationException) {
                $this->logValidationPayload($attemptContext, $query, $body, $files, $response);
            }

            throw $exception;
        }

        throw $lastException ?? new EsbUpstreamException(
            context: $context,
            upstreamMessage: 'The ESB request produced no response.',
        );
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<int|string, mixed>  $body
     * @param  list<array{name: string, contents: string, filename: string}>  $files
     */
    private function dispatch(string $method, EsbFamily $family, string $path, array $query, array $body, array $files): Response
    {
        $url = $this->connectionResolver->resolve($family).'/'.ltrim($path, '/');

        // Each host family is sent its own credential (ADR-039).
        $request = $this->tokenManager->authorize(Http::acceptJson(), $family)
            ->connectTimeout((int) $this->config->get('esb.timeouts.connect', 5))
            ->timeout((int) $this->config->get('esb.timeouts.request', 30));

        // No correlation header is sent. The vendor documents none, and sending
        // an undocumented header would be guesswork (docs/05-api-integration.md
        // marks this TBD).

        if ($query !== []) {
            $request = $request->withQueryParameters($query);
        }

        if ($files !== []) {
            foreach ($files as $file) {
                $request = $request->attach($file['name'], $file['contents'], $file['filename']);
            }

            // PendingRequest only merges attached files into a request that
            // carries a body option of its own format, even an empty one.
            return $request->send($method, $url, ['multipart' => []]);
        }

        return $body === []
            ? $request->send($method, $url)
            : $request->send($method, $url, ['json' => $body]);
    }

    private function parse(Response $response, EsbContext $context, bool $bareList = false, ?string $groupKey = null): EsbEnvelope
    {
        $decoded = $response->json();

        // ADR-027: an opted-in read whose documented success is a bare JSON
        // array. Only a successful HTTP status with a list body qualifies.
        if ($bareList && $response->successful() && is_array($decoded) && array_is_list($decoded)) {
            return new EsbEnvelope(code: ErrorCode::HTTP_SUCCESS, result: ['data' => $decoded]);
        }

        $envelope = $groupKey !== null ? GroupsResponse::tryEnvelope($response, $groupKey) : null;
        $envelope ??= is_array($decoded) ? EsbEnvelope::tryFromArray($decoded) : null;

        if ($envelope !== null) {
            return $envelope;
        }

        // ESB responses are untrusted input. A body we cannot parse is never
        // guessed at (docs/10-security.md).
        if ($response->serverError()) {
            throw new EsbUpstreamException(
                context: $context,
                upstreamMessage: sprintf('ESB returned HTTP %d with an unreadable body.', $response->status()),
            );
        }

        throw new EsbMalformedResponseException(
            context: $context,
            upstreamMessage: 'ESB response was not a recognisable envelope.',
        );
    }

    private function normalizeTransportFailure(Throwable $failure, EsbContext $context): EsbException
    {
        if ($failure instanceof EsbException) {
            return $failure;
        }

        if ($failure instanceof ConnectionException) {
            // Laravel raises ConnectionException for both a refused connection
            // and an exceeded timeout; the message is the only signal.
            $isTimeout = Str::contains(strtolower($failure->getMessage()), ['timed out', 'timeout']);

            return $isTimeout
                ? new EsbTimeoutException(context: $context, upstreamMessage: $failure->getMessage(), previous: $failure)
                : new EsbConnectionException(context: $context, upstreamMessage: $failure->getMessage(), previous: $failure);
        }

        return new EsbUpstreamException(
            context: $context,
            upstreamMessage: $failure->getMessage(),
            previous: $failure,
        );
    }

    /**
     * Write what was sent and what came back for a call the ESB refused as
     * invalid, under its correlation ID. The ESB often names no field
     * (`errors` empty), and then this is the only way to see why.
     *
     * Application log only, never integration_logs. Secrets are redacted by
     * key, files are named but their contents never included, and each body
     * is cut at PAYLOAD_LOG_MAX_BYTES. Off with esb.logging.validation_payloads.
     *
     * @param  array<string, mixed>  $query
     * @param  array<int|string, mixed>  $body
     * @param  list<array{name: string, contents: string, filename: string}>  $files
     */
    private function logValidationPayload(EsbContext $context, array $query, array $body, array $files, Response $response): void
    {
        if (! (bool) $this->config->get('esb.logging.validation_payloads', true)) {
            return;
        }

        try {
            $fileNames = [];

            foreach ($files as $file) {
                $fileNames[$file['name']][] = $file['filename'];
            }

            $decoded = $response->json();

            Log::warning('ESB validation refusal payload', [
                'correlation_id' => $context->correlationId,
                'operation' => $context->operation,
                'method' => $context->method,
                'path' => $context->path,
                'upstream_status' => $response->status(),
                'request_query' => $this->boundedPayload($this->redacted($query)),
                'request_body' => $this->boundedPayload($this->redacted($body)),
                'request_files' => $fileNames,
                'response_body' => is_array($decoded)
                    ? $this->boundedPayload($this->redacted($decoded))
                    : $this->truncated($response->body()),
            ]);
        } catch (Throwable $exception) {
            // A diagnostic aid must never replace the refusal it describes.
            Log::error('Failed to log an ESB validation refusal payload', [
                ...$context->toLogContext(),
                'reason' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return array<int|string, mixed>
     */
    private function redacted(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::SECRET_KEY_PATTERN, $key) === 1) {
                $values[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $values[$key] = $this->redacted($value);
            }
        }

        return $values;
    }

    /**
     * The payload as is when its JSON fits the bound, else its JSON cut short.
     *
     * @param  array<int|string, mixed>  $payload
     * @return array<int|string, mixed>|string
     */
    private function boundedPayload(array $payload): array|string
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($json === false) {
            return '[unencodable]';
        }

        return strlen($json) > self::PAYLOAD_LOG_MAX_BYTES ? $this->truncated($json) : $payload;
    }

    private function truncated(string $text): string
    {
        if (strlen($text) <= self::PAYLOAD_LOG_MAX_BYTES) {
            return $text;
        }

        return mb_strcut($text, 0, self::PAYLOAD_LOG_MAX_BYTES).' … [truncated]';
    }

    private function backoff(int $attempt): void
    {
        $baseDelayMs = (int) $this->config->get('esb.retry.base_delay_ms', 200);

        if ($baseDelayMs <= 0) {
            return;
        }

        usleep($baseDelayMs * (2 ** ($attempt - 1)) * 1000);
    }

    private function elapsedMs(float $startedAtMicro): int
    {
        return (int) round((microtime(true) - $startedAtMicro) * 1000);
    }

    /**
     * Record the call.
     *
     * Metadata only -- no headers, no payloads, no token. The Authorization
     * header and the login and refresh response bodies both carry secrets
     * (docs/05-api-integration.md).
     */
    private function record(
        EsbContext $context,
        \DateTimeInterface $startedAt,
        string $outcome,
        ?string $esbCode = null,
        ?string $safeErrorMessage = null,
    ): void {
        try {
            IntegrationLog::query()->create([
                'correlation_id' => $context->correlationId,
                'operation' => $context->operation,
                'family' => $context->family !== null ? $context->family->value : 'unknown',
                'connection' => $context->connection ?? $this->connectionResolver->connection(),
                'environment' => (string) $this->config->get('esb.environment'),
                'method' => $context->method ?? 'UNKNOWN',
                'path' => $context->path ?? '',
                'outcome' => $outcome,
                'esb_code' => $esbCode,
                'safe_error_message' => $safeErrorMessage,
                'upstream_status' => $context->httpStatus,
                'duration_ms' => $context->durationMs,
                'retry_count' => $context->retryCount,
                'user_id' => Auth::id(),
                'started_at' => $startedAt,
            ]);
        } catch (Throwable $exception) {
            // Losing an integration log entry must not take down the business
            // operation that produced it.
            Log::error('Failed to write integration log', [
                ...$context->toLogContext(),
                'reason' => $exception->getMessage(),
            ]);
        }
    }
}
