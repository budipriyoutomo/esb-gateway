/**
 * The ERP's attachment URLs as plain links, opened in a new tab. Shown
 * only when there is at least one; it sits under AttachmentActions, which
 * gives the section its heading.
 */
export function AttachmentLinks({ urls }: { urls: string[] }) {
    if (urls.length === 0) {
        return null;
    }

    return (
        <ul
            aria-label="Attachment files"
            className="-mt-3 flex flex-wrap gap-x-4 gap-y-1 text-sm"
        >
            {urls.map((url, index) => (
                <li key={url}>
                    <a
                        href={url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="underline underline-offset-4"
                    >
                        Attachment {index + 1}
                    </a>
                </li>
            ))}
        </ul>
    );
}
