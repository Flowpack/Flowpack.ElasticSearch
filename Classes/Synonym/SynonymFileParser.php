<?php
declare(strict_types=1);

namespace Flowpack\ElasticSearch\Synonym;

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
use Neos\Flow\Annotations as Flow;

/**
 * Reads synonym rules from a file in the format Elasticsearch uses for "synonyms_path":
 * one rule per line, terms separated by commas, explicit mappings with "=>".
 * Empty lines and lines starting with "#" are ignored.
 *
 * @Flow\Scope("singleton")
 */
class SynonymFileParser
{
    /**
     * @param string $pathAndFilename A local path or a resource:// URI
     * @return string[] The synonym rules
     * @throws Exception
     */
    public function parseFile(string $pathAndFilename): array
    {
        if (!is_file($pathAndFilename) || !is_readable($pathAndFilename)) {
            throw new Exception(sprintf('The synonym file "%s" does not exist or is not readable.', $pathAndFilename), 1796669501);
        }
        $content = file_get_contents($pathAndFilename);
        if ($content === false) {
            throw new Exception(sprintf('The synonym file "%s" could not be read.', $pathAndFilename), 1796669502);
        }

        try {
            return $this->parse($content);
        } catch (Exception $exception) {
            throw new Exception(sprintf('The synonym file "%s" is invalid: %s', $pathAndFilename, $exception->getMessage()), 1796669503, $exception);
        }
    }

    /**
     * @return string[] The synonym rules
     * @throws Exception
     */
    public function parse(string $content): array
    {
        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new Exception('The content is not valid UTF-8.', 1796669504);
        }

        $rules = [];
        foreach (preg_split('/\R/u', $content) as $lineNumber => $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $line) === 1) {
                throw new Exception(sprintf('Line %d contains control characters.', $lineNumber + 1), 1796669505);
            }
            $rules[] = $line;
        }

        return $rules;
    }
}
