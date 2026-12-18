<?php

declare(strict_types=1);

namespace App\Sync;

class PortfolioCsvParser
{
    /**
     * @return CsvPosition[]
     */
    public function parseFile(string $filePath): array
    {
        $content = file_get_contents($filePath);
        if (false === $content) {
            throw new \RuntimeException(sprintf('Could not read CSV file "%s".', $filePath));
        }

        return $this->parse($content);
    }

    /**
     * @return CsvPosition[]
     */
    public function parse(string $content): array
    {
        // Strip UTF-8 BOM if present
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        if (!mb_check_encoding($content, 'UTF-8')) {
            $converted = iconv('ISO-8859-1', 'UTF-8//IGNORE', $content);
            if (false !== $converted) {
                $content = $converted;
            }
        }

        $lines = preg_split('/\r\n|\n|\r/', $content) ?: [];
        $columnMap = null;
        $positions = [];

        foreach ($lines as $line) {
            if ('' === trim($line)) {
                continue;
            }

            $columns = str_getcsv($line, ';', '"', '');
            if (null === $columnMap) {
                $firstCell = trim($columns[0] ?? '');
                if ('ISIN' === strtoupper($firstCell)) {
                    $columnMap = $this->buildColumnMap($columns);
                }
                continue;
            }

            $isin = strtoupper(trim($columns[$columnMap['isin']] ?? ''));
            if ('' === $isin) {
                continue; // Skip footer/summary rows
            }

            $name = trim($columns[$columnMap['name']] ?? '');
            $quantityRaw = trim($columns[$columnMap['quantity']] ?? '');
            $initialPriceRaw = trim($columns[$columnMap['initialPrice']] ?? '');
            $currency = strtoupper(trim($columns[$columnMap['currency']] ?? 'EUR'));

            if ('' === $quantityRaw || '' === $initialPriceRaw) {
                continue;
            }

            $positions[] = new CsvPosition(
                isin: $isin,
                name: '' !== $name ? $name : $isin,
                quantity: $this->parseGermanFloat($quantityRaw),
                initialPrice: $this->parseGermanFloat($initialPriceRaw),
                currency: '' !== $currency ? $currency : 'EUR',
            );
        }

        if (null === $columnMap) {
            throw new \InvalidArgumentException('Kopfzeile (ISIN;Wertpapiername;...) wurde in der CSV-Datei nicht gefunden.');
        }

        return $positions;
    }

    /**
     * @param array<int, string|null> $header
     * @return array{isin: int, name: int, quantity: int, initialPrice: int, currency: int}
     */
    private function buildColumnMap(array $header): array
    {
        $normalized = array_map(fn (?string $cell): string => trim($cell ?? ''), $header);

        $isinIndex = array_search('ISIN', $normalized, true);
        $nameIndex = array_search('Wertpapiername', $normalized, true);
        $quantityIndex = array_search('Stück/Nominale', $normalized, true);
        $initialPriceIndex = array_search('Einstandskurs', $normalized, true);

        if (false === $isinIndex || false === $nameIndex || false === $quantityIndex || false === $initialPriceIndex) {
            throw new \InvalidArgumentException('Erforderliche CSV-Spalten fehlen (ISIN, Wertpapiername, Stück/Nominale, Einstandskurs).');
        }

        $currencyIndex = $initialPriceIndex + 1;
        if (($normalized[$currencyIndex] ?? '') !== 'Währung') {
            throw new \InvalidArgumentException('Die Währungsspalte direkt nach Einstandskurs wurde nicht gefunden.');
        }

        return [
            'isin' => $isinIndex,
            'name' => $nameIndex,
            'quantity' => $quantityIndex,
            'initialPrice' => $initialPriceIndex,
            'currency' => $currencyIndex,
        ];
    }

    private function parseGermanFloat(string $value): float
    {
        $normalized = str_replace('.', '', trim($value));
        $normalized = str_replace(',', '.', $normalized);

        if (!is_numeric($normalized)) {
            throw new \InvalidArgumentException(sprintf('Ungültiger Zahlenwert "%s" in CSV-Datei.', $value));
        }

        return (float) $normalized;
    }
}
