<?php

declare(strict_types=1);

namespace PyrxSynapse;

class TemplatesClient
{
    private Client $client;

    public function __construct(Client $client)
    {
        $this->client = $client;
    }

    /**
     * List all email templates.
     */
    public function list(): array
    {
        return $this->client->request('GET', '/v1/templates');
    }

    /**
     * Get a single template by slug.
     */
    public function get(string $slug): array
    {
        return $this->client->request('GET', "/v1/templates/{$slug}");
    }

    /**
     * Create a new email template.
     */
    public function create(array $params): array
    {
        return $this->client->request('POST', '/v1/templates', body: $params);
    }

    /**
     * Update an existing template by slug.
     */
    public function update(string $slug, array $params): array
    {
        return $this->client->request('PUT', "/v1/templates/{$slug}", body: $params);
    }

    /**
     * Delete a template by slug.
     */
    public function delete(string $slug): void
    {
        $this->client->request('DELETE', "/v1/templates/{$slug}");
    }

    /**
     * Preview a rendered template with sample data.
     */
    public function preview(string $slug, array $params): array
    {
        return $this->client->request('POST', "/v1/templates/{$slug}/preview", body: $params);
    }
}
