<?php

namespace App\Domain\Canonical;

/**
 * A customer to create, or to replace an existing one with ([ESB-074]).
 * The ERP's update replaces the contacts, branches and bank accounts, so a
 * draft for an update holds every row to keep, each with its ERP id.
 */
final readonly class CustomerDraft
{
    /**
     * @param  list<CustomerContact>  $pics
     * @param  list<CustomerBranch>  $branches
     * @param  list<CustomerBankAccount>  $banks
     */
    public function __construct(
        public string $name,
        public ?string $code,
        public ?int $categoryId,
        public int $paymentId,
        public ?int $paymentDueDays,
        public ?int $salesRepId,
        public ?string $receivableCoaNo,
        public bool $vatSubject,
        public bool $lockVat,
        public ?string $npwp,
        public ?string $taxName,
        public ?string $address,
        public ?string $block,
        public ?string $number,
        public ?string $rt,
        public ?string $rw,
        public ?string $subDistrict,
        public ?string $district,
        public ?string $city,
        public ?string $state,
        public ?string $country,
        public ?string $zipCode,
        public ?string $phone1,
        public ?string $phone2,
        public ?string $fax,
        public ?string $notes,
        public CustomerTaxAddress $taxAddress,
        /** @var list<CustomerContact> */
        public array $pics,
        /** @var list<CustomerBranch> */
        public array $branches,
        /** @var list<CustomerBankAccount> */
        public array $banks,
    ) {}
}
