<?php

namespace App\Service;

/** Écriture XLSX minimale (une feuille, chaînes en ligne, en-têtes en gras, formats numériques) sans dépendance. */
class XlsxWriter
{
    /**
     * @param list<string>                                   $headers
     * @param list<list<string|int|float|null>>              $rows
     * @param list<string>                                   $types   text|number|money|date par colonne
     * @param list<string|int|float|null>|null               $totals  ligne de totaux finale (facultative)
     *
     * @return string contenu binaire du fichier .xlsx
     */
    public function build(string $sheetName, array $headers, array $rows, array $types = [], ?array $totals = null): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('L’extension PHP zip est requise pour l’export XLSX.');
        }
        $sheetName = mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $sheetName) ?: 'Etat', 0, 31);
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><sheetData>';
        $xml .= $this->row(1, $headers, array_fill(0, count($headers), 'head'));
        $r = 2;
        foreach ($rows as $row) {
            $xml .= $this->row($r++, array_values($row), $types);
        }
        if ($totals !== null) {
            $xml .= $this->row($r, $totals, array_fill(0, count($totals), 'total'), $types);
        }
        $xml .= '</sheetData></worksheet>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
            .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            .'<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE8EEFF"/></patternFill></fill></fills>'
            .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'          // 0 normal
            .'<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'     // 1 money
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>' // 2 head
            .'<xf numFmtId="164" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyNumberFormat="1"/>' // 3 total money
            .'<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'              // 4 total text
            .'</cellXfs></styleSheet>';

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$this->esc($sheetName).'" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
        $zip->addFromString('xl/styles.xml', $styles);
        $zip->addFromString('xl/worksheets/sheet1.xml', $xml);
        $zip->close();
        $bin = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $bin;
    }

    /**
     * @param list<string|int|float|null> $values
     * @param list<string>                $kinds  type de la colonne, ou « head » / « total »
     * @param list<string>                $colTypes types réels des colonnes (pour la ligne de totaux)
     */
    private function row(int $index, array $values, array $kinds, array $colTypes = []): string
    {
        $out = '<row r="'.$index.'">';
        foreach (array_values($values) as $i => $v) {
            $ref = $this->col($i).$index;
            $kind = $kinds[$i] ?? 'text';
            if ($kind === 'head') {
                $out .= '<c r="'.$ref.'" t="inlineStr" s="2"><is><t>'.$this->esc((string) $v).'</t></is></c>';
            } elseif ($kind === 'total') {
                $isNum = is_int($v) || is_float($v);
                $out .= $isNum
                    ? '<c r="'.$ref.'" s="3"><v>'.$v.'</v></c>'
                    : '<c r="'.$ref.'" t="inlineStr" s="4"><is><t>'.$this->esc((string) $v).'</t></is></c>';
            } elseif (($kind === 'number' || $kind === 'money') && $v !== null && $v !== '' && is_numeric($v)) {
                $out .= '<c r="'.$ref.'"'.($kind === 'money' ? ' s="1"' : '').'><v>'.((float) $v).'</v></c>';
            } elseif ($v !== null && $v !== '') {
                $out .= '<c r="'.$ref.'" t="inlineStr"><is><t xml:space="preserve">'.$this->esc((string) $v).'</t></is></c>';
            }
        }

        return $out.'</row>';
    }

    private function col(int $i): string
    {
        $s = '';
        for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
            $s = chr(65 + ($i - 1) % 26).$s;
        }

        return $s;
    }

    private function esc(string $v): string
    {
        $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $v) ?? '';

        return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
