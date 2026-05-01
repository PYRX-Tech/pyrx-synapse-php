<?php

declare(strict_types=1);

namespace PyrxSynapse;

class ContactsClient
{
    private Client $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    /**
     * List contacts with optional filtering, pagination, and sorting.
     */
    public function list(
        ?string $search = null,
        ?int $page = null,
        ?int $perPage = null,
        ?string $sortBy = null,
        ?string $sortOrder = null,
    ): array {
        $params = [];
        if ($search !== null) {
            $params['search'] = $search;
        }
        if ($page !== null) {
            $params['page'] = (string) $page;
        }
        if ($perPage !== null) {
            $params['per_page'] = (string) $perPage;
        }
        if ($sortBy !== null) {
            $params['sort_by'] = $sortBy;
        }
        if ($sortOrder !== null) {
            $params['sort_order'] = $sortOrder;
        }

        return $this->client->request('GET', '/v1/contacts', params: $params);
    }

    /**
     * Get a single contact by ID.
     */
    public function get(string $contactId): array
    {
        return $this->client->request('GET', "/v1/contacts/{$contactId}");
    }

    /**
     * Update a contact by external ID.
     */
    public function update(string $externalId, array $data): array
    {
        return $this->client->request('PATCH', "/v1/contacts/{$externalId}", body: $data);
    }

    /**
     * Delete a contact by external ID.
     */
    public function delete(string $externalId): void
    {
        $this->client->request('DELETE', "/v1/contacts/{$externalId}");
    }
}
