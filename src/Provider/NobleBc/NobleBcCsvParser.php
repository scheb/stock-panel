<?php

declare(strict_types=1);

namespace App\Provider\NobleBc;

class NobleBcCsvParser
{
    private const string COLUMN_PREFIX = 'price-';

    public function extractCsvUrl(string $html): string
    {
        if (1 !== preg_match('/"csvFile"\s*:\s*\{[^}]*?"url"\s*:\s*"([^"]+\.csv)"/i', $html, $matches)) {
            throw new \RuntimeException('Could not find Noble BC CSV URL in page HTML.');
        }

        return str_replace('\/', '/', $matches[1]);
    }

    /**
     * @return array<string, list<NobleBcPricePoint>> Indexed by lowercase metal name
     */
    public function parse(string $csvContent, float $priceFactor): array
    {
        // Strip UTF-8 BOM if present
        $csvContent = preg_replace('/^\xEF\xBB\xBF/', '', $csvContent) ?? $csvContent;

        $lines = preg_split('/\r\n|\n|\r/', $csvContent) ?: [];
        $columnMap = null;
        $pricesByMetal = [];

        foreach ($lines as $line) {
            if ('' === trim($line)) {
                continue;
            }

            $columns = str_getcsv($line, ',', '"', '');
            if (null === $columnMap) {
                $columnMap = $this->buildColumnMap($columns);
                foreach ($columnMap as $metalName) {
                    $pricesByMetal[$metalName] = [];
                }
                continue;
            }

            $dateRaw = trim($columns[0] ?? '');
            $date = \DateTime::createFromFormat('!d/m/Y', $dateRaw);
            if (false === $date) {
                continue;
            }

            foreach ($columnMap as $index => $metalName) {
                $rawValue = trim($columns[$index] ?? '');
                if ('' === $rawValue || !is_numeric($rawValue)) {
                    continue;
                }

                $pricesByMetal[$metalName][] = new NobleBcPricePoint(
                    date: $date,
                    price: (float) $rawValue * $priceFactor,
                );
            }
        }

        if (null === $columnMap) {
            throw new \RuntimeException('Could not find header row in Noble BC CSV.');
        }

        foreach ($pricesByMetal as &$points) {
            usort(
                $points,
                static fn (NobleBcPricePoint $a, NobleBcPricePoint $b): int => $a->date <=> $b->date,
            );
        }
        unset($points);

        return $pricesByMetal;
    }

    /**
     * @param array<int, string|null> $header
     * @return array<int, string> Map of column index => lowercase metal name
     */
    private function buildColumnMap(array $header): array
    {
        $map = [];
        foreach ($header as $index => $column) {
            if (0 === $index) {
                continue;
            }

            $normalized = strtolower(trim($column ?? ''));
            if (str_starts_with($normalized, self::COLUMN_PREFIX)) {
                $metalName = substr($normalized, strlen(self::COLUMN_PREFIX));
                if ('' !== $metalName) {
                    $map[$index] = $metalName;
                }
            }
        }

        if (!$map) {
            throw new \RuntimeException('Could not find any metal price columns in Noble BC CSV header.');
        }

        return $map;
    }
}
