<?php

namespace App\Domain\Canonical;

/**
 * A supplier to create, or to write over an existing one (master sync,
 * [ESB-076]). For an update the rows hold every row to keep, each with the
 * ERP's id of the target row it is.
 */
final readonly class SupplierDraft
{
    /**
     * @param  list<SupplierContact>  $contacts
     * @param  list<SupplierBankAccount>  $bankAccounts
     * @param  list<SupplierProduct>  $products
     */
    public function __construct(
        public string $name,
        public ?string $code,
        public int $categoryId,
        public string $payableCoaNo,
        public string $advancePurchaseCoaNo,
        public ?string $address = null,
        public ?string $city = null,
        public ?string $state = null,
        public ?string $country = null,
        public ?string $zipCode = null,
        public ?string $phone1 = null,
        public ?string $phone2 = null,
        public ?string $fax = null,
        public ?string $npwp = null,
        public ?string $notes = null,
        public ?int $creditDays = null,
        /** Null: none is sent. */
        public ?int $paymentMethodId = null,
        public bool $vatSubject = false,
        public bool $lockVat = false,
        public bool $invoiceOnReceipt = false,
        public array $contacts = [],
        public array $bankAccounts = [],
        public array $products = [],
    ) {}
}
