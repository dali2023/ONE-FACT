<?php

namespace App\Service;

/**
 * Lecteur de tableurs (XLSX, CSV/TSV/TXT) sans dépendance externe.
 *
 * Retourne la première feuille (ou la feuille demandée) sous forme de lignes de chaînes.
 * Les dates XLSX (nombre de série) sont converties en AAAA-MM-JJ lorsque la cellule porte un format date.
 */
class SpreadsheetReader
{
    public const MAX_ROWS = 20000;
    public const MAX_COLUMNS = 80;

    /** @return list<string> extensions acceptées */
    public static function extensions(): array
    {
        return ['xlsx', 'csv', 'tsv', 'txt'];
    }

    /**
     * @return array{sheets: list<string>, sheet: int, headers: list<string>, rows: list<list<string>>, truncated: bool}
     */
    public function read(string $path, string $extension, int $sheet = 0): array
    {
        $extension = strtolower($extension);
        if ($extension === 'xlsx') {
            return $this->readXlsx($path, $sheet);
        }
        if (in_array($extension, ['csv', 'tsv', 'txt'], true)) {
            return $this->readCsv($path);
        }

        throw new \DomainException('Format non pris en charge. Utilisez un fichier .xlsx ou .csv.');
    }

    /** @return array{sheets: list<string>, sheet: int, headers: list<string>, rows: list<list<string>>, truncated: bool} */
    private function readCsv(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false || trim($content) === '') {
            throw new \DomainException('Le fichier est vide.');
        }
        // Encodage : BOM UTF-8, sinon UTF-8 valide, sinon Windows-1252.
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        } elseif (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        $firstLine = strtok($content, "\r\n") ?: '';
        $delimiter = ';';
        $best = -1;
        foreach ([';' => ';', ',' => ',', "\t" => "\t", '|' => '|'] as $candidate) {
            $count = substr_count($firstLine, $candidate);
            if ($count > $best) {
                $best = $count;
                $delimiter = $candidate;
            }
        }
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);
        $rows = [];
        $truncated = false;
        while (($data = fgetcsv($stream, 0, $delimiter, '"', '')) !== false) {
            if ($data === [null]) {
                continue;
            }
            $row = array_map(static fn ($v) => trim((string) $v), array_slice($data, 0, self::MAX_COLUMNS));
            if (implode('', $row) === '') {
                continue;
            }
            if (count($rows) > self::MAX_ROWS) {
                $truncated = true;
                break;
            }
            $rows[] = $row;
        }
        fclose($stream);

        return $this->finalize($rows, ['Feuille 1'], 0, $truncated);
    }

    /** @return array{sheets: list<string>, sheet: int, headers: list<string>, rows: list<list<string>>, truncated: bool} */
    private function readXlsx(string $path, int $sheetIndex): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \DomainException('L’extension PHP zip est requise pour lire les fichiers Excel.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            throw new \DomainException('Fichier Excel illisible ou corrompu.');
        }
        try {
            $workbook = $zip->getFromName('xl/workbook.xml');
            if ($workbook === false) {
                throw new \DomainException('Fichier Excel invalide (workbook.xml introuvable).');
            }
            $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels') ?: '';
            $targets = [];
            if ($relsXml !== '') {
                $rels = $this->xml($relsXml);
                foreach ($rels->Relationship ?? [] as $rel) {
                    $targets[(string) $rel['Id']] = (string) $rel['Target'];
                }
            }
            $wb = $this->xml($workbook);
            $names = [];
            $files = [];
            $i = 0;
            foreach ($wb->sheets->sheet ?? [] as $sheet) {
                $names[] = (string) $sheet['name'];
                $rid = (string) $sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                $target = $targets[$rid] ?? 'worksheets/sheet'.(++$i).'.xml';
                $target = ltrim($target, '/');
                $files[] = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
            }
            if (!$files) {
                throw new \DomainException('Aucune feuille trouvée dans le classeur.');
            }
            $sheetIndex = max(0, min($sheetIndex, count($files) - 1));
            $shared = $this->sharedStrings($zip);
            $dateStyles = $this->dateStyles($zip);
            $sheetXml = $zip->getFromName($files[$sheetIndex]);
            if ($sheetXml === false) {
                throw new \DomainException('Feuille illisible dans le classeur.');
            }
            $rows = [];
            $truncated = false;
            $reader = new \XMLReader();
            $reader->XML($sheetXml, null, LIBXML_NONET | LIBXML_COMPACT);
            while ($reader->read()) {
                if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->name !== 'row') {
                    continue;
                }
                $rowXml = simplexml_load_string($reader->readOuterXml(), 'SimpleXMLElement', LIBXML_NONET);
                if ($rowXml === false) {
                    continue;
                }
                $row = [];
                foreach ($rowXml->c as $cell) {
                    $col = $this->columnIndex((string) $cell['r']);
                    if ($col >= self::MAX_COLUMNS) {
                        continue;
                    }
                    $row[$col] = $this->cellValue($cell, $shared, $dateStyles);
                }
                if (!$row) {
                    continue;
                }
                $max = max(array_keys($row));
                $full = [];
                for ($c = 0; $c <= $max; ++$c) {
                    $full[] = trim($row[$c] ?? '');
                }
                if (implode('', $full) === '') {
                    continue;
                }
                if (count($rows) > self::MAX_ROWS) {
                    $truncated = true;
                    break;
                }
                $rows[] = $full;
            }
            $reader->close();

            return $this->finalize($rows, $names, $sheetIndex, $truncated);
        } finally {
            $zip->close();
        }
    }

    /**
     * @param list<list<string>> $rows
     * @param list<string>       $sheets
     *
     * @return array{sheets: list<string>, sheet: int, headers: list<string>, rows: list<list<string>>, truncated: bool}
     */
    private function finalize(array $rows, array $sheets, int $sheet, bool $truncated): array
    {
        if (count($rows) < 1) {
            throw new \DomainException('Le fichier ne contient aucune ligne.');
        }
        $headers = array_shift($rows);
        $width = count($headers);
        foreach ($rows as $r) {
            $width = max($width, count($r));
        }
        $width = min($width, self::MAX_COLUMNS);
        $headers = array_pad($headers, $width, '');
        foreach ($headers as $i => $h) {
            if ($h === '') {
                $headers[$i] = 'Colonne '.($i + 1);
            }
        }
        $rows = array_map(static fn (array $r) => array_pad(array_slice($r, 0, $width), $width, ''), $rows);

        return ['sheets' => $sheets, 'sheet' => $sheet, 'headers' => $headers, 'rows' => $rows, 'truncated' => $truncated];
    }

    /** @return list<string> */
    private function sharedStrings(\ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }
        $doc = $this->xml($xml);
        $out = [];
        foreach ($doc->si ?? [] as $si) {
            if (isset($si->t)) {
                $out[] = (string) $si->t;
                continue;
            }
            $text = '';
            foreach ($si->r ?? [] as $run) {
                $text .= (string) $run->t;
            }
            $out[] = $text;
        }

        return $out;
    }

    /** @return array<int, bool> index de style (cellXfs) => format date */
    private function dateStyles(\ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/styles.xml');
        if ($xml === false) {
            return [];
        }
        $doc = $this->xml($xml);
        $customDate = [];
        foreach ($doc->numFmts->numFmt ?? [] as $fmt) {
            $code = strtolower(preg_replace('/\[[^\]]*\]|"[^"]*"/', '', (string) $fmt['formatCode']) ?? '');
            if (preg_match('/[dmyhs]/', $code) === 1 && preg_match('/[0#]/', $code) !== 1) {
                $customDate[(int) $fmt['numFmtId']] = true;
            }
        }
        $builtin = array_flip([14, 15, 16, 17, 18, 19, 20, 21, 22, 45, 46, 47]);
        $styles = [];
        $i = 0;
        foreach ($doc->cellXfs->xf ?? [] as $xf) {
            $id = (int) $xf['numFmtId'];
            $styles[$i++] = isset($builtin[$id]) || isset($customDate[$id]);
        }

        return $styles;
    }

    /**
     * @param list<string>     $shared
     * @param array<int, bool> $dateStyles
     */
    private function cellValue(\SimpleXMLElement $cell, array $shared, array $dateStyles): string
    {
        $type = (string) $cell['t'];
        if ($type === 'inlineStr') {
            $text = '';
            if (isset($cell->is->t)) {
                $text = (string) $cell->is->t;
            } else {
                foreach ($cell->is->r ?? [] as $run) {
                    $text .= (string) $run->t;
                }
            }

            return $text;
        }
        $raw = isset($cell->v) ? (string) $cell->v : '';
        if ($raw === '') {
            return '';
        }
        if ($type === 's') {
            return $shared[(int) $raw] ?? '';
        }
        if ($type === 'b') {
            return $raw === '1' ? '1' : '0';
        }
        if ($type === 'str' || $type === 'e') {
            return $raw;
        }
        if (is_numeric($raw)) {
            if (($dateStyles[(int) $cell['s']] ?? false) === true) {
                $days = (float) $raw;
                $date = (new \DateTimeImmutable('1899-12-30 00:00:00'))->modify(sprintf('+%d days', (int) floor($days)));

                return $date->format('Y-m-d');
            }
            // Évite la notation scientifique et les artefacts flottants (ex. 0.1 + 0.2).
            $float = (float) $raw;
            if (floor($float) === $float && abs($float) < 1e15) {
                return (string) (int) $float;
            }

            return rtrim(rtrim(number_format($float, 6, '.', ''), '0'), '.');
        }

        return $raw;
    }

    private function columnIndex(string $ref): int
    {
        if (preg_match('/^([A-Z]+)/i', $ref, $m) !== 1) {
            return 0;
        }
        $n = 0;
        foreach (str_split(strtoupper($m[1])) as $ch) {
            $n = $n * 26 + (ord($ch) - 64);
        }

        return $n - 1;
    }

    private function xml(string $content): \SimpleXMLElement
    {
        $xml = simplexml_load_string($content, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOERROR);
        if ($xml === false) {
            throw new \DomainException('Fichier Excel invalide (XML illisible).');
        }

        return $xml;
    }
}
