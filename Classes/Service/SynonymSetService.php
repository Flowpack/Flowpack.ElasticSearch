<?php
declare(strict_types=1);

namespace Flowpack\ElasticSearch\Service;

/*
 * This file is part of the Flowpack.ElasticSearch package.
 *
 * (c) Contributors of the Flowpack Team - flowpack.org
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Flowpack\ElasticSearch\Domain\Model\Client;
use Flowpack\ElasticSearch\Exception;
use Flowpack\ElasticSearch\Synonym\SynonymFileParser;
use Flowpack\ElasticSearch\Transfer\Exception\ApiException;
use Neos\Flow\Annotations as Flow;

/**
 * Manages synonym sets through the Elasticsearch synonyms API (Elasticsearch 8.10 and later).
 *
 * Synonym sets are configured per client in "Flowpack.ElasticSearch.synonymSets.<client>.<setId>"
 * with either a "file" (one rule per line) or a list of "rules".
 *
 * @Flow\Scope("singleton")
 */
class SynonymSetService
{
    /**
     * Number of entries fetched per request when reading sets and rules
     */
    private const PAGE_SIZE = 1000;

    /**
     * @Flow\InjectConfiguration(path="synonymSets")
     * @var array|null
     */
    protected $configuration;

    /**
     * @Flow\Inject
     * @var SynonymFileParser
     */
    protected $synonymFileParser;

    /**
     * @return string[] The IDs of the synonym sets configured for the client
     */
    public function getConfiguredSetIds(Client $client): array
    {
        return array_map('strval', array_keys(array_filter($this->configuration[$client->getBundle()] ?? [], 'is_array')));
    }

    /**
     * @return string[] The rules configured for the given set
     * @throws Exception
     */
    public function getConfiguredRules(Client $client, string $setId): array
    {
        $setConfiguration = $this->configuration[$client->getBundle()][$setId] ?? null;
        if (!is_array($setConfiguration)) {
            throw new Exception(sprintf('The synonym set "%s" is not configured in "Flowpack.ElasticSearch.synonymSets.%s".', $setId, $client->getBundle()), 1796669601);
        }

        $hasFile = !empty($setConfiguration['file']);
        $hasRules = !empty($setConfiguration['rules']);
        if ($hasFile === $hasRules) {
            throw new Exception(sprintf('The synonym set "%s" must configure either "file" or "rules".', $setId), 1796669602);
        }

        if ($hasFile) {
            return $this->synonymFileParser->parseFile((string)$setConfiguration['file']);
        }
        if (!is_array($setConfiguration['rules'])) {
            throw new Exception(sprintf('The "rules" of synonym set "%s" must be a list of strings.', $setId), 1796669603);
        }

        return array_values(array_filter(array_map(static fn ($rule) => trim((string)$rule), $setConfiguration['rules']), static fn (string $rule) => $rule !== ''));
    }

    /**
     * @return array<string, int> Rule count per synonym set ID
     * @throws Exception
     */
    public function listSets(Client $client): array
    {
        $sets = [];
        $from = 0;
        do {
            $content = $client->request('GET', '/_synonyms', ['from' => $from, 'size' => self::PAGE_SIZE])->getTreatedContent();
            $results = $content['results'] ?? [];
            foreach ($results as $result) {
                $sets[(string)$result['synonyms_set']] = (int)$result['count'];
            }
            $from += self::PAGE_SIZE;
        } while ($results !== [] && $from < (int)($content['count'] ?? 0));

        return $sets;
    }

    /**
     * @return array<string, string> Synonym rules indexed by rule ID
     * @throws Exception
     */
    public function getRules(Client $client, string $setId): array
    {
        $rules = [];
        $from = 0;
        do {
            $content = $client->request('GET', $this->buildPath($setId), ['from' => $from, 'size' => self::PAGE_SIZE])->getTreatedContent();
            $results = $content['synonyms_set'] ?? [];
            foreach ($results as $rule) {
                $rules[(string)$rule['id']] = (string)$rule['synonyms'];
            }
            $from += self::PAGE_SIZE;
        } while ($results !== [] && $from < (int)($content['count'] ?? 0));

        return $rules;
    }

    /**
     * @throws Exception
     */
    public function exists(Client $client, string $setId): bool
    {
        try {
            $client->request('GET', $this->buildPath($setId), ['size' => 0]);
        } catch (ApiException $exception) {
            if ($exception->getResponse()->getStatusCode() === 404) {
                return false;
            }
            throw $exception;
        }

        return true;
    }

    /**
     * Creates the synonym set or replaces all of its rules. Elasticsearch reloads the search analyzers using it.
     *
     * @param string[] $rules
     * @return array The response of Elasticsearch, including "result" and "reload_analyzers_details"
     * @throws Exception
     */
    public function put(Client $client, string $setId, array $rules): array
    {
        $synonymsSet = array_map(static fn (string $rule) => ['synonyms' => $rule], array_values($rules));

        return $client->request('PUT', $this->buildPath($setId), [], json_encode(['synonyms_set' => $synonymsSet], JSON_THROW_ON_ERROR))->getTreatedContent() ?? [];
    }

    /**
     * Elasticsearch refuses to delete a synonym set that is used by an index.
     *
     * @throws Exception
     */
    public function delete(Client $client, string $setId): void
    {
        $client->request('DELETE', $this->buildPath($setId));
    }

    /**
     * Uploads the configured rules of the given (or all configured) synonym sets.
     *
     * @return array<string, array> The response of Elasticsearch per synonym set ID
     * @throws Exception
     */
    public function updateConfigured(Client $client, ?string $setId = null): array
    {
        $results = [];
        foreach ($setId === null ? $this->getConfiguredSetIds($client) : [$setId] as $id) {
            $results[$id] = $this->put($client, $id, $this->getConfiguredRules($client, $id));
        }

        return $results;
    }

    /**
     * Creates the configured synonym sets that do not exist yet. Existing sets are left untouched.
     * Indices referring to a missing synonym set cannot be created, so call this before creating them.
     *
     * @return string[] The IDs of the synonym sets that were created
     * @throws Exception
     */
    public function ensureConfigured(Client $client): array
    {
        $created = [];
        foreach ($this->getConfiguredSetIds($client) as $setId) {
            if (!$this->exists($client, $setId)) {
                $this->put($client, $setId, $this->getConfiguredRules($client, $setId));
                $created[] = $setId;
            }
        }

        return $created;
    }

    private function buildPath(string $setId): string
    {
        $setId = trim($setId);
        if ($setId === '') {
            throw new Exception('The synonym set ID must not be empty.', 1796669604);
        }

        return '/_synonyms/' . rawurlencode($setId);
    }
}
