<?php

namespace App\Observers;

use App\Enums\Currency;
use App\Enums\InvoiceStatus;
use App\Models\Address;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Invoice;
use App\Models\Organization;
use App\Support\LocalTime;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use LogicException;

class InvoiceObserver
{
    /**
     * Keeps status, amount paid and paid date consistent on every save: a Paid invoice is fully paid, Paid and Partial invoices carry a paid date (today in the organization timezone when empty), any other status has none. It applies the exchange rate rules and, when the invoice leaves Draft, copies the billed company's address onto it. When the contact of an existing invoice changes, the copy of the previous contact's name, email and phone (made when that contact's data was erased) is cleared: it belongs to the contact it was taken from.
     *
     * @throws LogicException When the currency or rate of an issued invoice changes, or a foreign-currency invoice is issued without a rate.
     * @throws ModelNotFoundException When the company belongs to another organization.
     */
    public function saving(Invoice $invoice): void
    {
        $this->resolveOrganization($invoice);
        $this->ensureCompanyOfOrganization($invoice);
        $this->snapshotBillingAddress($invoice);
        $this->clearBillingContactOnContactChange($invoice);
        $this->applyExchangeRateRules($invoice);

        $invoice->amount_paid ??= 0;

        $status = $invoice->status ?? InvoiceStatus::Draft;

        if ($status === InvoiceStatus::Paid) {
            $invoice->amount_paid = $invoice->amount;
        }

        if (in_array($status, [InvoiceStatus::Paid, InvoiceStatus::Partial], true)) {
            $invoice->paid_at ??= LocalTime::todayDate();

            return;
        }

        $invoice->paid_at = null;
    }

    private function clearBillingContactOnContactChange(Invoice $invoice): void
    {
        if (! $invoice->exists || ! $invoice->isDirty('contact_id')) {
            return;
        }

        $invoice->billing_contact_name = null;
        $invoice->billing_contact_email = null;
        $invoice->billing_contact_phone = null;
    }

    /**
     * Fills the organization, the Draft status, the home currency when none is given and, when empty, the creator (the authenticated user).
     */
    public function creating(Invoice $invoice): void
    {
        $invoice->created_by ??= Auth::id();

        $this->resolveOrganization($invoice);

        $invoice->currency ??= Currency::from($this->homeCurrencyCode($invoice));

        if (! $invoice->status) {
            $invoice->status = InvoiceStatus::Draft;
        }
    }

    /**
     * Takes the organization from the tenant context, then from the contact, then from the company (both read outside the tenant scope, which is empty without a tenant), when the invoice has none.
     */
    private function resolveOrganization(Invoice $invoice): void
    {
        if (! $invoice->organization_id && $organizationId = app(TenantContext::class)->id()) {
            $invoice->organization_id = $organizationId;
        }

        if (! $invoice->organization_id && $invoice->contact_id) {
            $invoice->organization_id = Contact::withTrashed()->withoutGlobalScope('organization')->whereKey($invoice->contact_id)->value('organization_id');
        }

        if (! $invoice->organization_id && $invoice->company_id) {
            $invoice->organization_id = Company::withTrashed()->withoutGlobalScope('organization')->whereKey($invoice->company_id)->value('organization_id');
        }
    }

    /**
     * A new or changed company must belong to the invoice's organization (a deleted one is still accepted: a kept company stays on its invoice).
     *
     * @throws ModelNotFoundException
     */
    private function ensureCompanyOfOrganization(Invoice $invoice): void
    {
        if (! $invoice->organization_id || ! $invoice->company_id || ! $invoice->isDirty('company_id')) {
            return;
        }

        Company::withTrashed()->forOrganization($invoice->organization_id)->findOrFail($invoice->company_id);
    }

    /**
     * When the invoice leaves Draft (new and not Draft, or Draft before and not now), copies the street, ZIP, city and country of the billed company's address onto it, or nulls them without a company or an address. Both reads go outside the tenant scope with an explicit organization filter; a deleted company is still read, a deleted address counts as none. Any other save leaves the copy alone.
     */
    private function snapshotBillingAddress(Invoice $invoice): void
    {
        $status = $invoice->status ?? InvoiceStatus::Draft;
        $leavesDraft = $status !== InvoiceStatus::Draft
            && (! $invoice->exists || $invoice->getOriginal('status') === InvoiceStatus::Draft);

        if (! $leavesDraft) {
            return;
        }

        $address = null;

        if ($invoice->company_id && $invoice->organization_id) {
            $addressId = Company::withTrashed()->forOrganization($invoice->organization_id)->whereKey($invoice->company_id)->value('address_id');
            $address = $addressId ? Address::forOrganization($invoice->organization_id)->find($addressId) : null;
        }

        foreach (['street', 'zip', 'city', 'country'] as $part) {
            $invoice->{'billing_'.$part} = filled($address?->{$part}) ? $address->{$part} : null;
        }
    }

    /**
     * The currency code of the invoice's own organization (USD when it has none), never the panel tenant's.
     */
    private function homeCurrencyCode(Invoice $invoice): string
    {
        return Organization::query()->find($invoice->organization_id)?->currencyCode() ?? Currency::Usd->value;
    }

    /**
     * An issued invoice keeps its currency and rate. A Draft in the home currency has no rate, an issued one in the home currency has rate 1, and a foreign-currency invoice can't be issued without a rate.
     */
    private function applyExchangeRateRules(Invoice $invoice): void
    {
        $frozen = $invoice->exists && $invoice->getOriginal('status') !== InvoiceStatus::Draft;

        if ($frozen) {
            if ($invoice->isDirty('currency') || $invoice->isDirty('exchange_rate')) {
                throw new LogicException("The currency and exchange rate of an issued invoice can't change.");
            }

            return;
        }

        $home = $this->homeCurrencyCode($invoice);
        $currency = $invoice->currency?->value ?? $home;
        $status = $invoice->status ?? InvoiceStatus::Draft;

        if ($status === InvoiceStatus::Draft) {
            if ($currency === $home) {
                $invoice->exchange_rate = null;
            }

            return;
        }

        if ($status === InvoiceStatus::Cancelled) {
            return;
        }

        if ($currency === $home) {
            $invoice->exchange_rate = '1';

            return;
        }

        if ($invoice->exchange_rate === null) {
            throw new LogicException("An invoice in another currency than the organization's needs an exchange rate before it is issued.");
        }
    }
}
