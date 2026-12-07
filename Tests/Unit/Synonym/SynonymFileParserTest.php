<?php
declare(strict_types=1);

namespace Flowpack\ElasticSearch\Tests\Unit\Synonym;

/*
 * This file is part of the Flowpack.ElasticSearch package.
 *
 * (c) Contributors of the Flowpack Team - flowpack.org
 *
 * This package is Open Source Software. For the full copyright and license
 * information, please view the LICENSE file which was distributed with this
 * source code.
 */

use Flowpack\ElasticSearch\Exception;
use Flowpack\ElasticSearch\Synonym\SynonymFileParser;
use Neos\Flow\Tests\UnitTestCase;

class SynonymFileParserTest extends UnitTestCase
{
    /**
     * @test
     */
    public function parseReturnsOneRulePerLineAndSkipsEmptyLinesAndComments(): void
    {
        $content = "# comment\r\nheirat,ehe\n\n   \n  pass => reisepass  \n#another\nmobilität, verkehr";

        self::assertSame(['heirat,ehe', 'pass => reisepass', 'mobilität, verkehr'], (new SynonymFileParser())->parse($content));
    }

    /**
     * @test
     */
    public function parseRejectsInvalidUtf8(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode(1796669504);

        (new SynonymFileParser())->parse("mobilit\xE4t, verkehr");
    }

    /**
     * @test
     */
    public function parseRejectsControlCharacters(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Line 2');

        (new SynonymFileParser())->parse("heirat, ehe\npass,\x01reisepass");
    }

    /**
     * @test
     */
    public function parseFileRejectsMissingFile(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode(1796669501);

        (new SynonymFileParser())->parseFile(__DIR__ . '/does-not-exist.txt');
    }
}
