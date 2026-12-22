<?php

namespace App\Services;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Minimal .xlsx reader built on the zip and SimpleXML extensions, so the
 * backend needs no spreadsheet package. It returns cell values as strings:
 * no formulas, styles or dates (formula cells give their cached value).
 */
class XlsxReader
{
    /**
     * Each sheet's rows are keyed by the 1-based Excel row number, and each
     * row's cells by 0-based column index.
     *
     * @return array<int, array{name: string, rows: array<int, array<int, string>>}>
     */
    public static function read(string $path): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The file is not a valid .xlsx workbook.');
        }

        try {
            $workbook = self::xml($zip, 'xl/workbook.xml');
            if (! $workbook) {
                throw new RuntimeException('The file is not a valid .xlsx workbook.');
            }

            $targets = [];
            $rels = self::xml($zip, 'xl/_rels/workbook.xml.rels');
            foreach ($rels?->Relationship ?? [] as $rel) {
                $target = ltrim((string) $rel['Target'], '/');
                $targets[(string) $rel['Id']] = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            }

            $strings = self::sharedStrings($zip);
            $sheets = [];
            foreach ($workbook->sheets->sheet ?? [] as $sheet) {
                $rid = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $xml = isset($targets[$rid]) ? self::xml($zip, $targets[$rid]) : null;
                $sheets[] = ['name' => (string) $sheet['name'], 'rows' => $xml ? self::rows($xml, $strings) : []];
            }

            return $sheets;
        } finally {
            $zip->close();
        }
    }

    private static function xml(ZipArchive $zip, string $name): ?SimpleXMLElement
    {
        $content = $zip->getFromName($name);
        if ($content === false) {
            return null;
        }
        $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);

        return $xml === false ? null : $xml;
    }

    /** @return array<int, string> */
    private static function sharedStrings(ZipArchive $zip): array
    {
        $xml = self::xml($zip, 'xl/sharedStrings.xml');
        $strings = [];
        foreach ($xml?->si ?? [] as $si) {
            $strings[] = self::richText($si);
        }

        return $strings;
    }

    /** Plain text of an <si> or <is> node: either a single <t> or rich-text runs <r><t>. */
    private static function richText(SimpleXMLElement $node): string
    {
        if (isset($node->t)) {
            return (string) $node->t;
        }
        $text = '';
        foreach ($node->r ?? [] as $run) {
            $text .= (string) $run->t;
        }

        return $text;
    }

    /** @return array<int, array<int, string>> */
    private static function rows(SimpleXMLElement $sheet, array $strings): array
    {
        $rows = [];
        foreach ($sheet->sheetData->row ?? [] as $row) {
            $rowNumber = (int) $row['r'];
            $cells = [];
            $next = 0;
            foreach ($row->c as $cell) {
                $ref = (string) $cell['r'];
                $col = $ref !== '' ? self::columnIndex($ref) : $next;
                $next = $col + 1;
                $type = (string) $cell['t'];
                $value = match ($type) {
                    's' => $strings[(int) $cell->v] ?? '',
                    'inlineStr' => isset($cell->is) ? self::richText($cell->is) : '',
                    'b' => ((string) $cell->v) === '1' ? 'TRUE' : 'FALSE',
                    'str', 'e' => (string) $cell->v,
                    default => self::number((string) $cell->v),
                };
                $cells[$col] = $value;
            }
            if ($rowNumber > 0) {
                $rows[$rowNumber] = $cells;
            }
        }

        return $rows;
    }

    /** Excel column letters of a cell reference ("AB12") to a 0-based index. */
    private static function columnIndex(string $ref): int
    {
        $letters = strtoupper(preg_replace('/\d+/', '', $ref));
        $index = 0;
        foreach (str_split($letters) as $char) {
            $index = $index * 26 + (ord($char) - 64);
        }

        return $index - 1;
    }

    /** Numbers stored as doubles: show whole numbers (years, IMEIs) without decimals or exponents. */
    private static function number(string $raw): string
    {
        if ($raw === '' || ! is_numeric($raw)) {
            return $raw;
        }
        $float = (float) $raw;
        if (floor($float) === $float && abs($float) < 1e18) {
            return sprintf('%.0f', $float);
        }

        return $raw;
    }
}
