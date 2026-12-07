<?php
declare(strict_types=1);

namespace Flowpack\ElasticSearch\Tests\Unit\Service;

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
use Flowpack\ElasticSearch\Service\SynonymSetService;
use Flowpack\ElasticSearch\Synonym\SynonymFileParser;
use Flowpack\ElasticSearch\Transfer\Exception\ApiException;
use Flowpack\ElasticSearch\Transfer\Response;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response as HttpResponse;
use Neos\Flow\Tests\UnitTestCase;
use PHPUnit\Framework\MockObject\MockObject;

class SynonymSetServiceTest extends UnitTestCase
{
    /**
     * @var SynonymSetService
     */
    private $synonymSetService;

    /**
     * @var Client&MockObject
     */
    private $clientMock;

    public function setUp(): void
    {
        $this->synonymSetService = new SynonymSetService();
        $this->inject($this->synonymSetService, 'synonymFileParser', new SynonymFileParser());
        $this->inject($this->synonymSetService, 'configuration', [
            'FunctionalTests' => [
                'from-file' => [
                    'file' => __DIR__ . '/../Fixtures/synonyms.txt',
                ],
                'from-rules' => [
                    'rules' => ['car, automobile', '  ', 'i-pod, i pod => ipod'],
                ],
            ],
            'OtherClient' => [
                'other' => ['rules' => ['a, b']],
            ],
        ]);

        $this->clientMock = $this->createMock(Client::class);
        $this->clientMock->method('getBundle')->willReturn('FunctionalTests');
    }

    /**
     * @test
     */
    public function getConfiguredSetIdsReturnsTheSetsOfTheClient(): void
    {
        self::assertSame(['from-file', 'from-rules'], $this->synonymSetService->getConfiguredSetIds($this->clientMock));
    }

    /**
     * @test
     */
    public function getConfiguredRulesReadsFileOrRules(): void
    {
        self::assertSame(['heirat, ehe', 'pass => reisepass'], $this->synonymSetService->getConfiguredRules($this->clientMock, 'from-file'));
        self::assertSame(['car, automobile', 'i-pod, i pod => ipod'], $this->synonymSetService->getConfiguredRules($this->clientMock, 'from-rules'));
    }

    /**
     * @test
     */
    public function getConfiguredRulesRejectsUnconfiguredSet(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode(1796669601);

        $this->synonymSetService->getConfiguredRules($this->clientMock, 'other');
    }

    /**
     * @test
     */
    public function putSendsAllRulesAsSynonymsSet(): void
    {
        $this->clientMock->expects(self::once())->method('request')
            ->with('PUT', '/_synonyms/from-rules', [], json_encode([
                'synonyms_set' => [
                    ['synonyms' => 'car, automobile'],
                    ['synonyms' => 'i-pod, i pod => ipod'],
                ],
            ], JSON_THROW_ON_ERROR))
            ->willReturn($this->createResponse(['result' => 'created']));

        $result = $this->synonymSetService->updateConfigured($this->clientMock, 'from-rules');

        self::assertSame(['from-rules' => ['result' => 'created']], $result);
    }

    /**
     * @test
     */
    public function getRulesFetchesAllPages(): void
    {
        $this->clientMock->expects(self::exactly(2))->method('request')
            ->withConsecutive(
                ['GET', '/_synonyms/from-rules', ['from' => 0, 'size' => 1000]],
                ['GET', '/_synonyms/from-rules', ['from' => 1000, 'size' => 1000]]
            )
            ->willReturnOnConsecutiveCalls(
                $this->createResponse(['count' => 1001, 'synonyms_set' => array_map(static fn (int $i) => ['id' => 'r' . $i, 'synonyms' => 'a' . $i . ', b'], range(1, 1000))]),
                $this->createResponse(['count' => 1001, 'synonyms_set' => [['id' => 'last', 'synonyms' => 'x, y']]])
            );

        $rules = $this->synonymSetService->getRules($this->clientMock, 'from-rules');

        self::assertCount(1001, $rules);
        self::assertSame('x, y', $rules['last']);
    }

    /**
     * @test
     */
    public function ensureConfiguredCreatesOnlyMissingSets(): void
    {
        $this->clientMock->expects(self::exactly(3))->method('request')
            ->withConsecutive(
                ['GET', '/_synonyms/from-file', ['size' => 0]],
                ['GET', '/_synonyms/from-rules', ['size' => 0]],
                ['PUT', '/_synonyms/from-rules']
            )
            ->willReturnCallback(function (string $method, string $path) {
                if ($method === 'GET' && $path === '/_synonyms/from-rules') {
                    throw $this->createNotFoundException();
                }
                return $this->createResponse(['result' => 'created']);
            });

        self::assertSame(['from-rules'], $this->synonymSetService->ensureConfigured($this->clientMock));
    }

    private function createResponse(array $content): Response
    {
        return new Response(new HttpResponse(200, [], json_encode($content, JSON_THROW_ON_ERROR)));
    }

    private function createNotFoundException(): ApiException
    {
        return new ApiException('not found', 1, new HttpResponse(404, [], '{"error":{"type":"resource_not_found_exception"},"status":404}'), new Request('GET', '/_synonyms/from-rules'));
    }
}
