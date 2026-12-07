<?php
declare(strict_types=1);

namespace Flowpack\ElasticSearch\Command;

/*
 * This file is part of the Flowpack.ElasticSearch package.
 *
 * (c) Contributors of the Flowpack Team - flowpack.org
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Flowpack\ElasticSearch\Domain\Factory\ClientFactory;
use Flowpack\ElasticSearch\Domain\Model\Client;
use Flowpack\ElasticSearch\Exception as ElasticSearchException;
use Flowpack\ElasticSearch\Service\SynonymSetService;
use Flowpack\ElasticSearch\Synonym\SynonymFileParser;
use Flowpack\ElasticSearch\Transfer\Exception\ApiException;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\Cli\CommandController;
use Neos\Flow\Http\Exception as HttpException;

/**
 * Manage synonym sets with the Elasticsearch synonyms API (Elasticsearch 8.10 and later)
 *
 * Configure synonym sets in "Flowpack.ElasticSearch.synonymSets.<client>.<setId>" and refer
 * to them in a search analyzer of an index with "synonyms_set" instead of "synonyms_path".
 *
 * @Flow\Scope("singleton")
 */
class SynonymsCommandController extends CommandController
{
    /**
     * @Flow\Inject
     * @var ClientFactory
     */
    protected $clientFactory;

    /**
     * @Flow\Inject
     * @var SynonymSetService
     */
    protected $synonymSetService;

    /**
     * @Flow\Inject
     * @var SynonymFileParser
     */
    protected $synonymFileParser;

    /**
     * List the synonym sets in Elasticsearch
     *
     * Shows all synonym sets with their number of rules and whether they are configured
     * in the current application.
     *
     * @param string|null $clientName The client name to use
     * @return void
     */
    public function listCommand(?string $clientName = null): void
    {
        $client = $this->createClient($clientName);
        $configuredSetIds = $this->synonymSetService->getConfiguredSetIds($client);
        try {
            $sets = $this->synonymSetService->listSets($client);
        } catch (ElasticSearchException | HttpException $exception) {
            $this->quitWithError('Unable to list the synonym sets.', $exception);
        }

        $rows = [];
        foreach ($sets as $setId => $count) {
            $rows[] = [$setId, $count, in_array($setId, $configuredSetIds, true) ? 'yes' : 'no'];
        }
        foreach (array_diff($configuredSetIds, array_keys($sets)) as $setId) {
            $rows[] = [$setId, '-', 'yes, missing in Elasticsearch'];
        }

        if ($rows === []) {
            $this->outputLine('There are no synonym sets.');
            return;
        }
        $this->output->outputTable($rows, ['Synonym set', 'Rules', 'Configured']);
    }

    /**
     * Show the rules of a synonym set
     *
     * @param string $id The ID of the synonym set
     * @param string|null $clientName The client name to use
     * @return void
     */
    public function showCommand(string $id, ?string $clientName = null): void
    {
        $client = $this->createClient($clientName);
        try {
            $rules = $this->synonymSetService->getRules($client, $id);
        } catch (ElasticSearchException | HttpException $exception) {
            $this->quitWithError(sprintf('Unable to read the synonym set <b>%s</b>.', $id), $exception);
        }

        $rows = [];
        foreach ($rules as $ruleId => $synonyms) {
            $rows[] = [$ruleId, $synonyms];
        }
        $this->output->outputTable($rows, ['Rule ID', 'Synonyms']);
        $this->outputFormatted('%d rules in synonym set <b>%s</b>', [count($rules), $id]);
    }

    /**
     * Upload the configured synonym sets
     *
     * Replaces all rules of the configured synonym sets in Elasticsearch with the rules from
     * their configured file or rule list, and creates missing sets. Elasticsearch reloads the
     * search analyzers using the sets.
     *
     * @param string|null $id Only upload this synonym set
     * @param string|null $clientName The client name to use
     * @return void
     */
    public function updateCommand(?string $id = null, ?string $clientName = null): void
    {
        $client = $this->createClient($clientName);
        $setIds = $id === null ? $this->synonymSetService->getConfiguredSetIds($client) : [$id];
        if ($setIds === []) {
            $this->outputFormatted('No synonym sets are configured for client <b>%s</b> in "Flowpack.ElasticSearch.synonymSets".', [$client->getBundle()]);
            return;
        }

        foreach ($setIds as $setId) {
            try {
                $rules = $this->synonymSetService->getConfiguredRules($client, $setId);
                $result = $this->synonymSetService->put($client, $setId, $rules);
            } catch (ElasticSearchException | HttpException $exception) {
                $this->quitWithError(sprintf('Unable to update the synonym set <b>%s</b>.', $setId), $exception);
            }
            $this->outputResult($setId, count($rules), $result);
        }
    }

    /**
     * Upload a synonym file into a synonym set
     *
     * Replaces all rules of the synonym set with the rules from the file, one rule per line.
     * The synonym set does not have to be configured.
     *
     * @param string $id The ID of the synonym set
     * @param string $file Path to the synonym file, e.g. resource://Vendor.Package/Private/synonyms.txt
     * @param string|null $clientName The client name to use
     * @return void
     */
    public function importCommand(string $id, string $file, ?string $clientName = null): void
    {
        $client = $this->createClient($clientName);
        try {
            $rules = $this->synonymFileParser->parseFile($file);
            $result = $this->synonymSetService->put($client, $id, $rules);
        } catch (ElasticSearchException | HttpException $exception) {
            $this->quitWithError(sprintf('Unable to import <b>%s</b> into the synonym set <b>%s</b>.', $file, $id), $exception);
        }
        $this->outputResult($id, count($rules), $result);
    }

    /**
     * Delete a synonym set
     *
     * Elasticsearch refuses to delete a synonym set that is still used by an index.
     *
     * @param string $id The ID of the synonym set
     * @param string|null $clientName The client name to use
     * @return void
     */
    public function deleteCommand(string $id, ?string $clientName = null): void
    {
        $client = $this->createClient($clientName);
        try {
            $this->synonymSetService->delete($client, $id);
        } catch (ElasticSearchException | HttpException $exception) {
            $this->quitWithError(sprintf('Unable to delete the synonym set <b>%s</b>.', $id), $exception);
        }
        $this->outputFormatted('Synonym set <b>%s</b> deleted', [$id]);
    }

    private function createClient(?string $clientName): Client
    {
        try {
            return $this->clientFactory->create($clientName);
        } catch (ElasticSearchException | HttpException $exception) {
            $this->quitWithError('Unable to create the client.', $exception);
        }
    }

    private function outputResult(string $setId, int $ruleCount, array $result): void
    {
        $this->outputFormatted('Synonym set <b>%s</b> %s with %d rules', [$setId, $result['result'] ?? 'updated', $ruleCount]);
        $reloadedIndices = [];
        foreach ($result['reload_analyzers_details']['reload_details'] ?? [] as $reloadDetails) {
            $reloadedIndices[] = $reloadDetails['index'];
        }
        if ($reloadedIndices !== []) {
            $this->outputFormatted('Search analyzers reloaded in: %s', [implode(', ', $reloadedIndices)], 2);
        }
    }

    /**
     * @return never
     */
    private function quitWithError(string $message, \Exception $exception)
    {
        $this->outputFormatted('<error>%s</error>', [$message]);
        $this->outputLine();
        $this->outputLine($exception->getMessage());
        if ($exception instanceof ApiException && $this->isUnsupportedApi($exception)) {
            $this->outputLine();
            $this->outputLine('Note: The synonyms API needs Elasticsearch 8.10 or later.');
        }
        $this->quit(1);
    }

    /**
     * Elasticsearch before 8.10 has no handler for "_synonyms" (8.x) or takes it for an index name (7.x)
     */
    private function isUnsupportedApi(ApiException $exception): bool
    {
        $response = $exception->getResponse();
        $response->getBody()->rewind();
        $body = $response->getBody()->getContents();

        return strpos($body, 'no handler found') !== false || strpos($body, 'invalid_index_name_exception') !== false;
    }
}
