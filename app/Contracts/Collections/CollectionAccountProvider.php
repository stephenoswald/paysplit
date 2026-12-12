<?php

namespace App\Contracts\Collections;

interface CollectionAccountProvider
{
    /** @param array{email:string, first_name:string, last_name:string, phone:string} $customer */
    public function createCustomer(array $customer): array;

    /** @param array<string, string> $identification
     * @return array<string, mixed>
     */
    public function validateCustomerIdentification(string $customerCode, array $identification): array;

    /** @return array<string, mixed> */
    public function assignDedicatedAccount(string $customerCode, string $preferredBank = 'test-bank'): array;

    /** @return array<string, mixed> */
    public function fetchCustomer(string $customerCodeOrEmail): array;

    /** @return array<string, mixed> */
    public function requeryDedicatedAccount(string $accountNumber, string $providerSlug, string $date): array;
}
