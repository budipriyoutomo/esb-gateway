<?php

namespace App\Domain\Canonical;

use JsonSerializable;

/**
 * One customer with everything the ERP keeps on it (ESB Core
 * GET /customer/{customerID}, [ESB-074]): contacts, own branches, bank
 * accounts and the tax address. paymentId is 1 for cash, 2 for credit.
 */
readonly class Customer implements JsonSerializable
{
    /**
     * @param  list<CustomerContact>  $pics
     * @param  list<CustomerBranch>  $branches
     * @param  list<CustomerBankAccount>  $banks
     */
    public function __construct(
        public string $provider,
        public int $id,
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
        public ?bool $active = null,
        public ?string $createdBy = null,
        public ?string $createdAt = null,
        public ?string $editedBy = null,
        public ?string $editedAt = null,
    ) {}

    /**
     * The customer as a draft: what an update would send to keep it as it is.
     */
    public function toDraft(): CustomerDraft
    {
        return new CustomerDraft(
            name: $this->name,
            code: $this->code,
            categoryId: $this->categoryId,
            paymentId: $this->paymentId,
            paymentDueDays: $this->paymentDueDays,
            salesRepId: $this->salesRepId,
            receivableCoaNo: $this->receivableCoaNo,
            vatSubject: $this->vatSubject,
            lockVat: $this->lockVat,
            npwp: $this->npwp,
            taxName: $this->taxName,
            address: $this->address,
            block: $this->block,
            number: $this->number,
            rt: $this->rt,
            rw: $this->rw,
            subDistrict: $this->subDistrict,
            district: $this->district,
            city: $this->city,
            state: $this->state,
            country: $this->country,
            zipCode: $this->zipCode,
            phone1: $this->phone1,
            phone2: $this->phone2,
            fax: $this->fax,
            notes: $this->notes,
            taxAddress: $this->taxAddress,
            pics: $this->pics,
            branches: $this->branches,
            banks: $this->banks,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return get_object_vars($this);
    }
}
