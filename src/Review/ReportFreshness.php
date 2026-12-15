<?php

declare(strict_types=1);

namespace MohamedFayez\AiAssistant\Review;

/**
 * How current the discovery report is that a published write's evidence digest was computed from. The digest
 * (authorization, ownership, classification) comes from `ai:discover`, so a report older than the code is evidence
 * of OLD code. Cheap on purpose: the report's own `generated_at`, its sha256 and one mtime scan of the PHP files.
 */
final class ReportFreshness
{
    private const MAX_FILES = 100000;

    /**
     * @param  list<string>  $scanRoots  Directories whose PHP files are the code the report describes.
     * @param  int  $maxAgeSeconds  0 = no age limit.
     */
    public function __construct(private string $reportPath, private array $scanRoots, private int $maxAgeSeconds) {}

    /**
     * @return ?array{generated_at: ?string, sha256: string, age_seconds: ?int, warnings: list<string>} null when there is no readable report
     */
    public function assess(int $now): ?array
    {
        $json = is_file($this->reportPath) ? @file_get_contents($this->reportPath) : false;

        if (! is_string($json)) {
            return null;
        }

        $report = json_decode($json, true);
        $generated = is_array($report) && is_string($report['meta']['generated_at'] ?? null) ? $report['meta']['generated_at'] : null;
        $at = $generated !== null ? strtotime($generated) : false;
        $at = $at !== false ? $at : ((int) @filemtime($this->reportPath) ?: null);
        $age = $at !== null ? max(0, $now - $at) : null;
        $warnings = [];

        if ($at === null) {
            $warnings[] = 'the discovery report has no usable timestamp';
        } else {
            [$newest, $file] = $this->newestPhp();

            if ($newest > $at) {
                $warnings[] = 'the discovery report is older than the newest PHP file ('.$file.', '.gmdate('Y-m-d\TH:i:s\Z', $newest).'): run ai:discover again so the write evidence reflects the current code';
            }

            if ($this->maxAgeSeconds > 0 && $age !== null && $age > $this->maxAgeSeconds) {
                $warnings[] = 'the discovery report is older than the configured limit of '.self::human($this->maxAgeSeconds).': run ai:discover again';
            }
        }

        return ['generated_at' => $generated, 'sha256' => hash('sha256', $json), 'age_seconds' => $age, 'warnings' => $warnings];
    }

    public static function human(int $seconds): string
    {
        if ($seconds >= 86400) {
            return intdiv($seconds, 86400).' day(s)';
        }

        return $seconds >= 3600 ? intdiv($seconds, 3600).' hour(s)' : max(0, intdiv($seconds, 60)).' minute(s)';
    }

    /**
     * @return array{0: int, 1: string} newest mtime and its file (relative to its root)
     */
    private function newestPhp(): array
    {
        $newest = 0;
        $name = '';
        $seen = 0;

        foreach ($this->scanRoots as $root) {
            if (! is_dir($root)) {
                continue;
            }

            try {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

                foreach ($files as $file) {
                    if (++$seen > self::MAX_FILES) {
                        break 2;
                    }

                    if ($file->isFile() && strtolower($file->getExtension()) === 'php' && $file->getMTime() > $newest) {
                        $newest = $file->getMTime();
                        $name = ltrim(substr($file->getPathname(), strlen($root)), '/\\');
                    }
                }
            } catch (\Throwable) {
                // An unreadable directory only makes the check less thorough.
            }
        }

        return [$newest, $name];
    }
}
