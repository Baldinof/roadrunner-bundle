<?php

declare(strict_types=1);

namespace Baldinof\RoadRunnerBundle\RoadRunnerBridge\HttpFoundationWorker;

use Riverline\MultiPartParser\StreamedPart;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Parses multipart/form-data bodies forwarded untouched by RoadRunner (`http.raw_body: true`).
 *
 * Requires the optional "riverline/multipart-parser" package.
 *
 * @internal
 */
final class MultipartFormDataParser
{
    private int $maxFileUploads;
    private int|float $maxFileSize;
    private string $tmpDir;

    public function __construct(?int $maxFileUploads = null, int|float|null $maxFileSize = null, ?string $tmpDir = null)
    {
        $this->maxFileUploads = $maxFileUploads ?? (\ini_get('file_uploads') ? (int) \ini_get('max_file_uploads') : 0);
        $this->maxFileSize = $maxFileSize ?? UploadedFile::getMaxFilesize();
        $this->tmpDir = $tmpDir ?? (\ini_get('upload_tmp_dir') ?: sys_get_temp_dir());
    }

    public static function isSupported(): bool
    {
        return class_exists(StreamedPart::class);
    }

    /**
     * @return array{0: array<mixed>, 1: array<mixed>, 2: list<string>} Fields, uploads (RoadRunner format) and created temporary files
     */
    public function parse(string $contentType, string $body): array
    {
        $boundary = StreamedPart::getHeaderOption($contentType, 'boundary');

        if (!\is_string($boundary) || $boundary === '') {
            return [[], [], []];
        }

        $parts = [];

        try {
            foreach (self::splitParts($body, $boundary) as $rawPart) {
                $stream = fopen('php://temp', 'r+');

                if ($stream === false) {
                    return [[], [], []];
                }

                fwrite($stream, $rawPart);

                // Each part is parsed on its own: its headers and body are read from a stream that holds nothing else
                $parts[] = new StreamedPart($stream);
            }
        } catch (\InvalidArgumentException|\LogicException) {
            return [[], [], []];
        }

        $fields = [];
        $fileNames = [];
        $uploads = [];
        $tmpFiles = [];

        foreach ($parts as $part) {
            $name = $part->getName();

            if ($name === null || $name === '') {
                continue;
            }

            /** @var string $content */
            $content = $part->getBody();
            $fileName = $part->getFileName();

            if ($fileName === null) {
                $fields[] = rawurlencode($name).'='.rawurlencode($content);

                continue;
            }

            if (\count($uploads) >= $this->maxFileUploads) {
                continue;
            }

            $upload = [
                'name' => $fileName,
                'mime' => $part->getMimeType(),
                'tmpName' => '',
                'error' => \UPLOAD_ERR_OK,
                'size' => \strlen($content),
            ];

            if ($fileName === '' && $content === '') {
                $upload['error'] = \UPLOAD_ERR_NO_FILE;
            } elseif ($upload['size'] > $this->maxFileSize) {
                $upload['error'] = \UPLOAD_ERR_INI_SIZE;
            } else {
                $tmpName = @tempnam($this->tmpDir, 'rr_upload_');

                if ($tmpName === false) {
                    $upload['error'] = \UPLOAD_ERR_CANT_WRITE;
                } else {
                    $tmpFiles[] = $tmpName;

                    if (file_put_contents($tmpName, $content) === false) {
                        $upload['error'] = \UPLOAD_ERR_CANT_WRITE;
                    } else {
                        $upload['tmpName'] = $tmpName;
                    }
                }
            }

            $fileNames[] = rawurlencode($name).'='.\count($uploads);
            $uploads[] = $upload;
        }

        // Let parse_str() handle field names like PHP does ("a[b][]", max_input_vars, ...)
        parse_str(implode('&', $fields), $parsedFields);
        parse_str(implode('&', $fileNames), $files);

        // Replace upload indexes by their upload
        array_walk_recursive($files, function (mixed &$value) use ($uploads): void {
            if (\is_string($value)) {
                $value = $uploads[(int) $value];
            }
        });

        return [$parsedFields, $files, $tmpFiles];
    }

    /**
     * Splits a multipart body on its "CRLF--boundary" delimiters (RFC 2046).
     *
     * riverline/multipart-parser cannot be trusted to find the end of a part: when the content ends with a "\r"
     * it removes that byte too, silently truncating uploads (https://github.com/Riverline/multipart-parser/issues/71).
     * Only the headers and body of each (non multipart) part are parsed by the library.
     *
     * @return list<string> Raw parts: headers, empty line and body. Empty when the body is malformed.
     */
    private static function splitParts(string $body, string $boundary): array
    {
        $delimiter = "\r\n--".$boundary;
        // The first delimiter has no CRLF before it
        $data = "\r\n".$body;

        $delimiterOffset = self::findDelimiter($data, $delimiter, 0);
        $parts = [];

        while ($delimiterOffset !== null) {
            $afterDelimiter = $delimiterOffset + \strlen($delimiter);

            if (substr($data, $afterDelimiter, 2) === '--') {
                return $parts;
            }

            $lineEnd = strpos($data, "\r\n", $afterDelimiter);

            if ($lineEnd === false) {
                break;
            }

            // The CRLF ending the boundary line can also start the next delimiter (empty part)
            $nextOffset = self::findDelimiter($data, $delimiter, $lineEnd);

            if ($nextOffset !== null && $nextOffset > $lineEnd) {
                $parts[] = substr($data, $lineEnd + 2, $nextOffset - $lineEnd - 2);
            }

            $delimiterOffset = $nextOffset;
        }

        // No closing delimiter
        return [];
    }

    /**
     * Finds a delimiter that is a whole boundary line, not the start of a longer line like "--boundaryX".
     */
    private static function findDelimiter(string $data, string $delimiter, int $offset): ?int
    {
        while (($position = strpos($data, $delimiter, $offset)) !== false) {
            $rest = substr($data, $position + \strlen($delimiter), 1024);

            if (preg_match('/\A(?:--|[ \t]*\r\n)/', $rest) === 1) {
                return $position;
            }

            $offset = $position + 1;
        }

        return null;
    }
}
