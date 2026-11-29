<?php

declare(strict_types=1);

namespace MarjovanLier\XhprofTrace;

use JsonException;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Output\OutputInterface;

use function array_filter;
use function array_key_exists;
use function array_reduce;
use function file_get_contents;
use function is_array;
use function is_file;
use function json_decode;
use function number_format;
use function str_starts_with;
use function strlen;
use function strpos;
use function substr;
use function uasort;

use const ARRAY_FILTER_USE_KEY;
use const JSON_THROW_ON_ERROR;

/**
 * The report table: one row per profiled function, summed over every saved run.
 *
 * Times are in milliseconds and memory changes in kilobytes. "Excl." is the function's own share,
 * without the functions it called. The highest exclusive wall time is the last row.
 *
 * @internal
 * @see \MarjovanLier\XhprofTrace\ReportTest
 */
final readonly class Report
{
    /**
     * Prefixes of classes to be excluded from the report.
     */
    private const array EXCLUDED_PREFIXES = [
        'Zend_',
        'Composer\\',
        'PHPStan\\',
    ];

    /**
     * The column titles.
     */
    private const array HEADERS = [
        'Function',
        'Calls',
        'Wall incl. (ms)',
        'Wall excl. (ms)',
        'CPU excl. (ms)',
        // xhprof records the change in memory, which is negative when a function frees more than it takes.
        'Memory change excl. (KB)',
        'Runs',
    ];

    /**
     * The separator xhprof puts between a caller and the function it called.
     */
    private const string CALL_SEPARATOR = '==>';


    /**
     * @param list<string> $files The profile files to sum.
     */
    public function __construct(
        private array $files,
    ) {}


    /**
     * Writes the table.
     */
    public function render(OutputInterface $output): void
    {
        $table = new Table($output);
        $table->setHeaders(self::HEADERS);

        foreach ($this->totals() as $name => $data) {
            $table->addRow([
                $name,
                $data['ct'],
                number_format($data['wt'] / 1000, decimals: 2),
                number_format($data['excl_wt'] / 1000, decimals: 2),
                number_format($data['excl_cpu'] / 1000, decimals: 2),
                number_format($data['excl_mu'] / 1024, decimals: 1),
                $data['runs'],
            ]);
        }

        $table->render();
    }


    /**
     * Sums the per-function totals of every profile and sorts them by exclusive wall time, highest last.
     *
     * @return array<string, array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int, runs: int}>
     */
    private function totals(): array
    {
        // The helpers keep no state, so they are static. Rector keeps a private static method static only
        // when a static method or a static closure calls it, as this closure does.
        $totals = array_reduce(
            $this->files,
            /**
             * @param array<string, array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int, runs: int}> $totals
             *
             * @return array<string, array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int, runs: int}>
             */
            static fn(array $totals, string $file): array => self::withFileTotals($totals, self::totalsOfFile($file)),
            initial: [],
        );

        // The hottest functions end up last, just above the prompt.
        uasort(
            $totals,
            /**
             * @param array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int, runs: int} $first
             * @param array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int, runs: int} $second
             */
            static fn(array $first, array $second): int => $first['excl_wt'] <=> $second['excl_wt'],
        );

        return $totals;
    }


    /**
     * Adds the totals of one profile to the totals of the profiles before it.
     *
     * @param array<string, array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int, runs: int}> $totals
     * @param array<string, array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int}> $fileTotals
     *
     * @return array<string, array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int, runs: int}>
     */
    private static function withFileTotals(array $totals, array $fileTotals): array
    {
        foreach ($fileTotals as $name => $row) {
            if (!array_key_exists($name, $totals)) {
                $totals[$name] = $row + ['runs' => 1];

                continue;
            }

            $total = $totals[$name];
            $totals[$name] = [
                'ct' => $total['ct'] + $row['ct'],
                'wt' => $total['wt'] + $row['wt'],
                'excl_wt' => $total['excl_wt'] + $row['excl_wt'],
                'excl_cpu' => $total['excl_cpu'] + $row['excl_cpu'],
                'excl_mu' => $total['excl_mu'] + $row['excl_mu'],
                'runs' => $total['runs'] + 1,
            ];
        }

        return $totals;
    }


    /**
     * Reads one profile file and totals it per function.
     *
     * @return array<string, array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int}>
     */
    private static function totalsOfFile(string $file): array
    {
        $isFile = is_file($file);

        if (!$isFile) {
            return [];
        }

        $contents = file_get_contents($file);

        if ($contents === false) {
            return [];
        }

        try {
            return self::totalsPerFunction(json_decode($contents, associative: true, flags: JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            // A file cut off mid-write cannot be decoded and has nothing to report.
            return [];
        }
    }


    /**
     * Turns one decoded profile into totals per function.
     *
     * xhprof stores one entry per caller and callee pair, so a function called from several places
     * is summed over all of them. Its exclusive ("excl_") figures are its inclusive figures minus
     * those of every function it called.
     *
     * @param mixed $profile The decoded file; anything but an array (a file holding "null", saved by an
     *                       older version) has nothing to report.
     *
     * @return array<string, array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int}>
     */
    private static function totalsPerFunction(mixed $profile): array
    {
        if (!is_array($profile)) {
            return [];
        }

        /** @var array<array-key, array{ct: int, wt: int, cpu: int, mu: int, pmu: int}> $profile */
        $report = [];

        foreach ($profile as $key => $call) {
            // Every key is "caller==>callee" except the root, "main()", which has no caller.
            // json_decode() turns a numeric key into an int; no function name is numeric, but a file can hold one.
            $pair = (string) $key;
            $separator = strpos($pair, self::CALL_SEPARATOR);
            $callee = $separator === false ? $pair : substr($pair, $separator + strlen(self::CALL_SEPARATOR));
            $report[$callee] = self::withCall($report[$callee] ?? self::emptyRow(), $call);

            if ($separator === false) {
                continue;
            }

            $caller = substr($pair, offset: 0, length: $separator);
            $report[$caller] = self::withoutCall($report[$caller] ?? self::emptyRow(), $call);
        }

        // Excluded functions are dropped only now, so their time is still taken off their callers.
        return array_filter($report, self::isReported(...), ARRAY_FILTER_USE_KEY);
    }


    /**
     * Returns the totals of a function in one profile before any of its calls are counted.
     *
     * @return array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int}
     */
    private static function emptyRow(): array
    {
        return ['ct' => 0, 'wt' => 0, 'excl_wt' => 0, 'excl_cpu' => 0, 'excl_mu' => 0];
    }


    /**
     * Adds a call to the totals of the function that was called.
     *
     * @param array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int} $row
     * @param array{ct: int, wt: int, cpu: int, mu: int, pmu: int} $call
     *
     * @return array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int}
     */
    private static function withCall(array $row, array $call): array
    {
        return [
            'ct' => $row['ct'] + $call['ct'],
            'wt' => $row['wt'] + $call['wt'],
            'excl_wt' => $row['excl_wt'] + $call['wt'],
            'excl_cpu' => $row['excl_cpu'] + $call['cpu'],
            'excl_mu' => $row['excl_mu'] + $call['mu'],
        ];
    }


    /**
     * Takes a call off the exclusive totals of the function that made it.
     *
     * @param array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int} $row
     * @param array{ct: int, wt: int, cpu: int, mu: int, pmu: int} $call
     *
     * @return array{ct: int, wt: int, excl_wt: int, excl_cpu: int, excl_mu: int}
     */
    private static function withoutCall(array $row, array $call): array
    {
        return [
            'ct' => $row['ct'],
            'wt' => $row['wt'],
            'excl_wt' => $row['excl_wt'] - $call['wt'],
            'excl_cpu' => $row['excl_cpu'] - $call['cpu'],
            'excl_mu' => $row['excl_mu'] - $call['mu'],
        ];
    }


    /**
     * Whether a function appears in the report, which leaves out the classes of EXCLUDED_PREFIXES.
     */
    private static function isReported(string $functionName): bool
    {
        $prefixes = array_filter(
            self::EXCLUDED_PREFIXES,
            static fn(string $prefix): bool => str_starts_with($functionName, $prefix),
        );

        return $prefixes === [];
    }
}
