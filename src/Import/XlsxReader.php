<?php

declare(strict_types=1);

namespace OctavaWMS\WooCommerceInventory\Import;

use OctavaWMS\WooCommerceInventory\Storage\StorageException;
use SimpleXMLElement;
use ZipArchive;

/** Bounded read-only XLSX ingestion. Formulas, macros and external links never run. */
final class XlsxReader
{
    public const MAX_ROWS = 500;

    public function read(string $path): array
    {
        if (!class_exists(ZipArchive::class) || !function_exists('simplexml_load_string')) {
            throw new StorageException('xlsx_extensions');
        }
        if (!is_file($path) || filesize($path) > 2 * 1024 * 1024) {
            throw new StorageException('xlsx_limit');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new StorageException('invalid_xlsx');
        }
        try {
            if ($zip->numFiles > 2000) {
                throw new StorageException('xlsx_limit');
            }
            $size = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $size += $entry['size'];
                if ($size > 16 * 1024 * 1024 || $entry['size'] > 4 * 1024 * 1024 || preg_match('#(?:^|/)(?:externalLinks|embeddings)/|\.bin$#i', $entry['name'])) {
                    throw new StorageException('xlsx_limit');
                }
            }
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $sheets = $workbook->xpath('//*[local-name()="sheets"]/*[local-name()="sheet"]');
            if (!$sheets) {
                throw new StorageException('invalid_xlsx');
            }
            $sheet = $sheets[0];
            $attributes = $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
            $relationship = (string) $attributes['id'];
            $target = null;
            foreach ($this->xml($zip, 'xl/_rels/workbook.xml.rels')->xpath('//*[local-name()="Relationship"]') as $rel) {
                if ((string) $rel['Id'] === $relationship && (string) $rel['TargetMode'] !== 'External') {
                    $target = (string) $rel['Target'];
                }
            }
            if (!$target || str_contains($target, '..') || str_contains($target, '\\') || str_contains($target, ':')) {
                throw new StorageException('invalid_xlsx');
            }
            $sheetPath = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/' . $target;
            if (!preg_match('#^xl/worksheets/[A-Za-z0-9_.-]+\.xml$#D', $sheetPath)) {
                throw new StorageException('invalid_xlsx');
            }
            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach ($this->xml($zip, 'xl/sharedStrings.xml')->xpath('//*[local-name()="si"]') as $shared) {
                    $strings[] = $this->text($shared);
                }
            }
            $rows = [];
            $seen = [];
            foreach ($this->xml($zip, $sheetPath)->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
                $number = (int) $row['r'];
                if ($number < 1 || $number > self::MAX_ROWS + 1 || isset($seen[$number])) {
                    throw new StorageException('xlsx_limit');
                }
                $seen[$number] = true;
                $cells = array_fill(0, 8, '');
                $formulas = [];
                $seenCells = [];
                foreach ($row->xpath('./*[local-name()="c"]') as $cell) {
                    if (!preg_match('/^([A-H])' . $number . '$/D', (string) $cell['r'], $match)) {
                        throw new StorageException('xlsx_layout');
                    }
                    $column = ord($match[1]) - ord('A');
                    if (isset($seenCells[$column])) {
                        throw new StorageException('xlsx_layout');
                    }
                    $seenCells[$column] = true;
                    $formula = $cell->xpath('./*[local-name()="f"]');
                    $value = (string) ($cell->xpath('./*[local-name()="v"]')[0] ?? '');
                    if ($formula !== []) {
                        $value = '=' . (string) $formula[0];
                        $formulas[] = $column;
                    } elseif ((string) $cell['t'] === 's') {
                        if (!ctype_digit($value) || !array_key_exists((int) $value, $strings)) {
                            throw new StorageException('invalid_xlsx');
                        }
                        $value = $strings[(int) $value];
                    } elseif ((string) $cell['t'] === 'inlineStr') {
                        $value = $this->text($cell);
                    }
                    if (strlen($value) > 8192 || !preg_match('//u', $value)) {
                        throw new StorageException('xlsx_limit');
                    }
                    $cells[$column] = $value;
                }
                if (implode('', $cells) !== '') {
                    $rows[] = ['row' => $number, 'cells' => $cells, 'formula_columns' => $formulas];
                }
            }
            usort($rows, static fn ($a, $b) => $a['row'] <=> $b['row']);
            if (count($rows) < 2 || $rows[0]['row'] !== 1 || $rows[0]['cells'][0] === '' || $rows[0]['cells'][1] === '' || $rows[0]['cells'][4] === '') {
                throw new StorageException('xlsx_layout');
            }
            $headers = array_shift($rows)['cells'];
            return ['sha256' => hash_file('sha256', $path), 'sheet' => (string) $sheet['name'], 'headers' => $headers, 'rows' => $rows];
        } finally {
            $zip->close();
        }
    }

    private function xml(ZipArchive $zip, string $name): SimpleXMLElement
    {
        $raw = $zip->getFromName($name);
        if ($raw === false || preg_match('/<!DOCTYPE|<!ENTITY/i', $raw)) {
            throw new StorageException('invalid_xlsx');
        }
        $old = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($raw, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
            if ($xml === false) {
                throw new StorageException('invalid_xlsx');
            }
            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($old);
        }
    }

    private function text(SimpleXMLElement $node): string
    {
        return implode('', array_map(static fn ($text) => (string) $text, $node->xpath('.//*[local-name()="t"]')));
    }
}
