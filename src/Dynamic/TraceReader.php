<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Dynamic;

/**
 * Reads the trace files of one directory into a TraceSet. Hostile-input safe: only
 * `trace-*.jsonl` directly in the directory, symlinks refused, streaming line reader
 * with line, file, total and file-count caps, strict validation of every record.
 * A file is accepted or rejected as a whole (with a reason); a malformed line only
 * drops that line.
 */
final class TraceReader
{
    /** Slack over max_file_bytes for the closing `truncated` record. */
    private const FILE_SLACK = 1024;

    /**
     * @param  list<string>  $environments  Header environments accepted (config dynamic.environments).
     */
    public function __construct(
        private int $maxFileBytes = 52428800,
        private int $maxTotalBytes = 67108864,
        private int $maxFiles = 1000,
        private array $environments = ['testing'],
        private int $maxObservations = 20000,
        private int $maxFileObservations = 10000,
    ) {}

    public function read(string $dir): TraceSet
    {
        if (! is_dir($dir) || ! is_readable($dir)) {
            return new TraceSet([], [], [], $dir, ["Trace directory is not readable: {$dir}"]);
        }

        $names = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (TraceFormat::isFileName($name)) {
                $names[] = $name;
            }
        }
        sort($names, SORT_STRING);

        $observations = [];
        $files = [];
        $rejected = [];
        $warnings = [];
        $seen = [];
        $total = 0;
        $overflowed = false;

        foreach ($names as $index => $name) {
            $path = rtrim($dir, '/').'/'.$name;

            if ($index >= $this->maxFiles) {
                $rejected[] = ['file' => $name, 'reason' => "file limit exceeded (dynamic.max_files = {$this->maxFiles})"];

                continue;
            }
            if (is_link($path)) {
                $rejected[] = ['file' => $name, 'reason' => 'symlink refused'];

                continue;
            }
            if (! is_file($path) || ! is_readable($path)) {
                $rejected[] = ['file' => $name, 'reason' => 'not a readable regular file'];

                continue;
            }

            $size = (int) filesize($path);
            if ($size > $this->maxFileBytes + self::FILE_SLACK) {
                $rejected[] = ['file' => $name, 'reason' => "file larger than dynamic.max_file_bytes ({$this->maxFileBytes})"];

                continue;
            }
            if ($total + $size > $this->maxTotalBytes) {
                $rejected[] = ['file' => $name, 'reason' => "total size limit exceeded (dynamic.max_total_bytes = {$this->maxTotalBytes})"];

                continue;
            }

            // Bytes are counted whether or not the content is accepted: a rejected file was still read.
            $total += $size;

            [$info, $fileObservations, $reason] = $this->readFile($path, $name, $size);
            if ($reason !== null) {
                $rejected[] = ['file' => $name, 'reason' => $reason];

                continue;
            }

            foreach ($fileObservations as $key => $observation) {
                if (isset($seen[$key])) {
                    continue; // Identical to one already kept: adds nothing.
                }
                if (count($observations) >= $this->maxObservations) {
                    $info['truncated'] = true;
                    $overflowed = true;

                    break;
                }
                $seen[$key] = true;
                $observations[] = $observation;
            }

            if ($info['observation_cap']) {
                $warnings[] = "Trace file {$name} has more than dynamic.max_file_observations ({$this->maxFileObservations}) observations; the rest were ignored.";
            }
            unset($info['observation_cap']);
            $files[] = $info;
        }

        if ($overflowed) {
            $warnings[] = "Trace observations exceed dynamic.max_observations ({$this->maxObservations}); the rest were ignored.";
        }

        return new TraceSet($observations, $files, $rejected, $dir, $warnings);
    }

    /**
     * @return array{0: array<string, mixed>|null, 1: array<string, Observation>, 2: string|null} Observations keyed by their fingerprint (deduplicated).
     */
    private function readFile(string $path, string $name, int $size): array
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return [null, [], 'cannot open file'];
        }

        $observations = [];
        $header = null;
        $records = 0;
        $invalid = 0;
        $truncated = false;
        $capped = false;
        $reason = null;

        try {
            $lineNo = 0;
            while (($line = $this->nextLine($handle)) !== null) {
                $lineNo++;

                if ($line === false) {
                    if ($lineNo === 1) {
                        return [null, [], 'oversize header line'];
                    }
                    $invalid++;

                    continue;
                }

                $data = json_decode($line, true);

                if ($lineNo === 1) {
                    $reason = $this->headerRejection($data);
                    if ($reason !== null) {
                        return [null, [], $reason];
                    }
                    $header = $data;

                    continue;
                }

                if (! is_array($data) || ! is_string($data['type'] ?? null)) {
                    $invalid++;

                    continue;
                }

                switch ($data['type']) {
                    case 'request':
                        try {
                            $observation = Observation::fromRecord($data, $name);
                            $records++;
                            if (count($observations) < $this->maxFileObservations) {
                                $observations[$observation->fingerprint()] = $observation;
                            } elseif (! isset($observations[$observation->fingerprint()])) {
                                $truncated = true;
                                $capped = true;
                            }
                        } catch (\InvalidArgumentException) {
                            $invalid++;
                        }
                        break;

                    case 'refused':
                        return [null, [], 'recorder refused: '.$this->sanitize($data['reason'] ?? '')];

                    case 'truncated':
                        $truncated = true;
                        break;

                    default:
                        // Unknown record types are ignored (forward compatibility within a schema version).
                        break;
                }
            }
        } finally {
            fclose($handle);
        }

        if ($header === null) {
            return [null, [], 'empty file (no header)'];
        }

        $sha = hash_file('sha256', $path);
        if ($sha === false) {
            return [null, [], 'cannot hash file'];
        }

        return [[
            'name' => $name,
            'sha256' => $sha,
            'bytes' => $size,
            'records' => $records,
            'invalid_lines' => $invalid,
            'truncated' => $truncated,
            'observation_cap' => $capped,
            'env' => (string) $header['env'],
            'created_at' => $this->sanitize($header['created_at'] ?? ''),
            'package_version' => $this->sanitize($header['package_version'] ?? ''),
        ], $observations, null];
    }

    /**
     * @param  mixed  $header
     */
    private function headerRejection($header): ?string
    {
        if (! is_array($header) || ($header['type'] ?? null) !== 'header') {
            return 'first line is not a header';
        }
        if (($header['schema_version'] ?? null) !== TraceFormat::SCHEMA_VERSION) {
            return 'unsupported trace schema_version — re-record with this package version';
        }
        $env = $header['env'] ?? null;
        if (! is_string($env) || ! in_array($env, array_intersect($this->environments, ['testing', 'local']), true)) {
            return 'header environment is not allowed (dynamic.environments)';
        }
        if (($header['db']['test_database'] ?? null) !== true) {
            return 'recorded against a database that is not a test database';
        }

        return null;
    }

    /**
     * Next line without its newline; false for an oversize line (consumed and dropped);
     * null at end of file.
     *
     * @param  resource  $handle
     * @return string|false|null
     */
    private function nextLine($handle)
    {
        $line = fgets($handle, TraceFormat::MAX_LINE_BYTES + 2);
        if ($line === false) {
            return null;
        }

        if (substr($line, -1) === "\n") {
            return rtrim($line, "\r\n");
        }

        if (feof($handle)) {
            return strlen($line) > TraceFormat::MAX_LINE_BYTES ? false : $line;
        }

        // No newline within the limit: an oversize line. Skip the rest of it.
        while (($rest = fgets($handle, 8192)) !== false) {
            if (substr($rest, -1) === "\n") {
                break;
            }
        }

        return false;
    }

    /**
     * @param  mixed  $value
     */
    private function sanitize($value): string
    {
        $text = is_scalar($value) ? (string) $value : '';

        return substr(preg_replace('/[^\x20-\x7E]/', '', $text) ?? '', 0, 200);
    }
}
