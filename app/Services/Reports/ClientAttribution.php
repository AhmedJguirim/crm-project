<?php

namespace App\Services\Reports;

use App\Models\Company;
use App\Models\Contact;
use App\Models\Deal;
use App\Models\Invoice;
use Illuminate\Support\Collection;

/**
 * Decides which client (a company or a contact) an invoice counts for in the per-client reports: the company it is
 * billed to, else the company of its deal, else its contact's only live company, else the contact itself. An erased
 * contact's row is labelled with the name kept on its invoices.
 */
final class ClientAttribution
{
    /**
     * Loads, in a constant number of queries, what the attribution rule needs for the given (company, contact, deal)
     * triples and returns the function that maps one triple to its client. It is never called with both the company
     * and the contact empty (the invoices table refuses that).
     *
     * @param  Collection<int, object>  $pairs  rows with `company_id`, `contact_id` and `deal_id`
     * @return callable(?int, ?int, ?int): array{key: string, label: string, kind: string}
     */
    public static function resolver(Collection $pairs): callable
    {
        $dealIds = $pairs->pluck('deal_id')->filter()->unique()->values();
        $contactIds = $pairs->pluck('contact_id')->filter()->unique()->values();

        $dealCompanyIds = $dealIds->isEmpty()
            ? collect()
            : Deal::query()->whereIn('id', $dealIds)->whereNotNull('company_id')->pluck('company_id', 'id');

        $companyIds = $pairs->pluck('company_id')->filter()->concat($dealCompanyIds->values())->unique()->values();

        $companies = $companyIds->isEmpty()
            ? collect()
            : Company::withTrashed()->whereIn('id', $companyIds)->get(['id', 'name', 'deleted_at'])->keyBy('id');

        $contacts = $contactIds->isEmpty()
            ? collect()
            : Contact::withTrashed()->whereIn('id', $contactIds)->with('companies:id,name')->get()->keyBy('id');

        $erasedIds = $contacts->filter(fn (Contact $contact): bool => $contact->isErased())->keys();

        $keptNames = $erasedIds->isEmpty()
            ? collect()
            : Invoice::query()->whereIn('contact_id', $erasedIds)->whereNotNull('billing_contact_name')->distinct()->pluck('billing_contact_name', 'contact_id');

        return function (?int $companyId, ?int $contactId, ?int $dealId) use ($dealCompanyIds, $companies, $contacts, $keptNames): array {
            $company = $companyId !== null ? $companies->get($companyId) : null;

            if (! $company instanceof Company && $dealId !== null && $dealCompanyIds->has($dealId)) {
                $company = $companies->get($dealCompanyIds->get($dealId));
            }

            if ($company instanceof Company) {
                return [
                    'key' => 'company-'.$company->id,
                    'label' => $company->name.($company->trashed() ? ' (deleted)' : ''),
                    'kind' => 'Company',
                ];
            }

            $contact = $contactId !== null ? $contacts->get($contactId) : null;

            if ($contact instanceof Contact && $contact->companies->count() === 1) {
                $liveCompany = $contact->companies->first();

                return ['key' => 'company-'.$liveCompany->id, 'label' => $liveCompany->name, 'kind' => 'Company'];
            }

            return [
                'key' => 'contact-'.$contactId,
                'label' => ($keptNames->get($contactId) ?? $contact?->name ?? 'Contact #'.$contactId).($contact?->trashed() ? ' (deleted)' : ''),
                'kind' => 'Contact',
            ];
        };
    }
}
