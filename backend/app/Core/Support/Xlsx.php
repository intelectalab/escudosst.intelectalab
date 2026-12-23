<?php

namespace App\Core\Support;

use App\Core\Http\Middleware\AuditExports;
use ZipArchive;

/**
 * Libro de Excel (.xlsx) corporativo (Office Open XML) sin librerías externas:
 *  - Encabezado con franja azul marino combinada (título), subtítulo con fecha/conteo combinado y cabeceras estilizadas.
 *  - Anchos de columna calculados automáticamente según el contenido real (nunca columnas estrechas de 6 caracteres).
 *  - Bordes finos, rayado alterno (zebra), texto ajustado, filtros automáticos y fila de títulos fija.
 *  - Compatible con marca de agua de médico ocupacional / auditor externo (docs/05 §4.1 y §4.5).
 */
final class Xlsx
{
    /** Marca de agua para el próximo libro (p. ej. la exportación médica con el nombre del médico); se limpia al usarse. */
    public static ?string $watermark = null;

    /**
     * Libro .xlsx con diseño corporativo; la fila $headerRow (1-based) es la fila de cabeceras de la tabla.
     *
     * Para las plantillas de carga:
     *
     * @param  array<int, array{values: list<string>, strict: bool}>  $lists  columna (desde 0) → lista desplegable; si no es
     *                                                                        estricta se puede escribir otro valor
     * @param  list<list<string>>  $guide  hoja «Cómo llenar» (la primera fila son los títulos)
     */
    public static function build(string $sheet, array $rows, int $headerRow, array $lists = [], array $guide = []): string
    {
        // docs/05 §4.1 y §4.5: exportación médica y del auditor externo con marca (fila 1 y encabezado y pie de cada página impresa).
        $stamp = self::$watermark ?? Watermark::forAuditor();
        self::$watermark = null;
        if ($stamp !== null) {
            array_unshift($rows, [$stamp]);
            $headerRow++;
        }
        // M-AUD RN-AUD-05: número de filas exportadas (las que siguen a la fila de títulos) para la bitácora.
        AuditExports::$rows = max(0, count($rows) - $headerRow);

        $esc = fn ($s) => htmlspecialchars((string) $s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $col = function (int $i): string {
            $s = '';
            for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
                $s = chr(65 + ($i - 1) % 26).$s;
            }

            return $s;
        };

        $colCount = max(1, ...array_map(fn ($r) => is_array($r) ? count($r) : 1, $rows ?: [[]]));
        $last = $col($colCount - 1);

        // Calcular anchos de columna automáticamente usando la fila de títulos y las filas de datos (ignorando banners de 1 celda).
        $widths = array_fill(0, $colCount, 14);
        foreach ($rows as $ri => $row) {
            $n = $ri + 1;
            if ($n < $headerRow) {
                continue;
            }
            foreach (array_values($row) as $ci => $val) {
                if ($val === null || $val === '') {
                    continue;
                }
                $lines = explode("\n", (string) $val);
                $maxLine = 0;
                foreach ($lines as $ln) {
                    $len = mb_strlen($ln, 'UTF-8');
                    if ($len > $maxLine) {
                        $maxLine = $len;
                    }
                }
                $need = (int) ceil($maxLine * 1.15) + 4;
                if ($n === $headerRow) {
                    $need += 3; // espacio extra para la flecha del autofiltro
                }
                if ($need > ($widths[$ci] ?? 14)) {
                    $widths[$ci] = min(48, max(14, $need));
                }
            }
        }
        $colsXml = '';
        for ($ci = 0; $ci < $colCount; $ci++) {
            $idx = $ci + 1;
            $w = $widths[$ci] ?? 18;
            $colsXml .= "<col min=\"{$idx}\" max=\"{$idx}\" width=\"{$w}\" customWidth=\"1\"/>";
        }

        // Combinaciones para título, subtítulo y marca de agua (filas de 1 sola celda antes de $headerRow).
        $merges = [];
        $titleRow = $stamp !== null ? 2 : 1;

        $xmlRows = '';
        foreach ($rows as $ri => $row) {
            $n = $ri + 1;
            $vals = array_values($row);
            $isBanner = $n < $headerRow && count($vals) <= 1 && trim((string) ($vals[0] ?? '')) !== '';
            if ($isBanner && $colCount > 1) {
                $merges[] = "A{$n}:{$last}{$n}";
            }

            $rowAttr = '';
            if ($stamp !== null && $n === 1) {
                $rowAttr = ' ht="22" customHeight="1"';
            } elseif ($n === $titleRow && $n < $headerRow) {
                $rowAttr = ' ht="28" customHeight="1"';
            } elseif ($n < $headerRow && $isBanner) {
                $rowAttr = ' ht="20" customHeight="1"';
            } elseif ($n === $headerRow) {
                $rowAttr = ' ht="25" customHeight="1"';
            }

            $cells = '';
            // Para filas de datos, rellenamos todas las columnas de la tabla para que los bordes y el rayado queden parejos.
            $limit = ($n >= $headerRow) ? $colCount : count($vals);
            for ($ci = 0; $ci < $limit; $ci++) {
                $val = $vals[$ci] ?? null;
                $ref = $col($ci).$n;
                $isNum = is_int($val) || is_float($val);

                if ($stamp !== null && $n === 1) {
                    $styleId = 8; // marca de agua
                } elseif ($n === $titleRow && $n < $headerRow) {
                    $styleId = 1; // banner azul marino título
                } elseif ($n < $headerRow) {
                    $styleId = 2; // subtítulo/metadatos azul suave
                } elseif ($n === $headerRow) {
                    $styleId = 3; // cabecera de tabla
                } else {
                    $odd = (($n - $headerRow) % 2) === 0;
                    $styleId = $isNum ? ($odd ? 7 : 6) : ($odd ? 5 : 4);
                }

                if ($val === null || $val === '') {
                    if ($n >= $headerRow) {
                        $cells .= "<c r=\"{$ref}\" s=\"{$styleId}\"/>";
                    }

                    continue;
                }

                $cells .= $isNum
                    ? "<c r=\"{$ref}\" s=\"{$styleId}\"><v>{$val}</v></c>"
                    : "<c r=\"{$ref}\" t=\"inlineStr\" s=\"{$styleId}\"><is><t xml:space=\"preserve\">{$esc($val)}</t></is></c>";
            }

            // En filas combinadas de banner, pintar el fondo en todas las celdas combinadas para WPS/Excel.
            if ($isBanner && $colCount > 1) {
                $bannerStyle = ($stamp !== null && $n === 1) ? 8 : ($n === $titleRow ? 1 : 2);
                for ($ci = 1; $ci < $colCount; $ci++) {
                    $ref = $col($ci).$n;
                    $cells .= "<c r=\"{$ref}\" s=\"{$bannerStyle}\"/>";
                }
            }

            $xmlRows .= "<row r=\"{$n}\"{$rowAttr}>{$cells}</row>";
        }

        $mergeXml = $merges
            ? '<mergeCells count="'.count($merges).'">'.implode('', array_map(fn ($m) => "<mergeCell ref=\"{$m}\"/>", $merges)).'</mergeCells>'
            : '';

        $sheetName = mb_substr(preg_replace('/[\\\\\/?*\[\]:]/', ' ', $sheet) ?: 'Datos', 0, 31);

        $sheetXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            ."<sheetViews><sheetView workbookViewId=\"0\"><pane ySplit=\"{$headerRow}\" topLeftCell=\"A".($headerRow + 1).'" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            ."<cols>{$colsXml}</cols>"
            ."<sheetData>{$xmlRows}</sheetData>"
            // El orden de estos bloques lo fija el formato: filtro, celdas combinadas y listas desplegables.
            ."<autoFilter ref=\"A{$headerRow}:{$last}".count($rows).'"/>'
            .$mergeXml
            .self::validations($lists, $headerRow, $col)
            .'<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
            .($stamp !== null ? '<headerFooter><oddHeader>&amp;C'.$esc(str_replace('&', '&&', $stamp)).'</oddHeader><oddFooter>&amp;C'.$esc(str_replace('&', '&&', $stamp)).'</oddFooter></headerFooter>' : '')
            .'</worksheet>';

        // Estilos corporativos EscudoSST:
        //  0: base
        //  1: título principal (blanco negrita 13pt, fondo azul marino #0D3B6E)
        //  2: subtítulo / metadatos (gris azulado 9.5pt itálica, fondo #EEF4FB)
        //  3: cabecera de tabla (blanco negrita 10pt, fondo #1B4F8A, borde)
        //  4: dato texto par (blanco, borde fino #CBD5E1, ajuste de texto)
        //  5: dato texto impar (zebra #F8FAFC, borde fino #CBD5E1, ajuste de texto)
        //  6: dato número par (alineado derecha, borde fino)
        //  7: dato número impar (zebra #F8FAFC, alineado derecha, borde fino)
        //  8: marca de agua (rojo oscuro negrita 9.5pt, fondo #FEF2F2)
        $stylesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="5">'
                .'<font><sz val="10"/><color rgb="FF1E293B"/><name val="Calibri"/></font>'
                .'<font><b/><sz val="13"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
                .'<font><i/><sz val="9.5"/><color rgb="FF475569"/><name val="Calibri"/></font>'
                .'<font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
                .'<font><b/><sz val="9.5"/><color rgb="FF991B1B"/><name val="Calibri"/></font>'
            .'</fonts>'
            .'<fills count="7">'
                .'<fill><patternFill patternType="none"/></fill>'
                .'<fill><patternFill patternType="gray125"/></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FF0D3B6E"/></patternFill></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FFEEF4FB"/></patternFill></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FF1B4F8A"/></patternFill></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FFF8FAFC"/></patternFill></fill>'
                .'<fill><patternFill patternType="solid"><fgColor rgb="FFFEF2F2"/></patternFill></fill>'
            .'</fills>'
            .'<borders count="3">'
                .'<border/>'
                .'<border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom></border>'
                .'<border><left style="thin"><color rgb="FF0D3B6E"/></left><right style="thin"><color rgb="FF0D3B6E"/></right><top style="thin"><color rgb="FF0D3B6E"/></top><bottom style="medium"><color rgb="FF0D3B6E"/></bottom></border>'
            .'</borders>'
            .'<cellStyleXfs count="1"><xf/></cellStyleXfs>'
            .'<cellXfs count="9">'
                .'<xf fontId="0" fillId="0" borderId="0"/>'
                .'<xf fontId="1" fillId="2" borderId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center" indent="1"/></xf>'
                .'<xf fontId="2" fillId="3" borderId="0" applyFont="1" applyFill="1" applyAlignment="1"><alignment horizontal="left" vertical="center" indent="1"/></xf>'
                .'<xf fontId="3" fillId="4" borderId="2" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center" wrapText="1"/></xf>'
                .'<xf fontId="0" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>'
                .'<xf fontId="0" fillId="5" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>'
                .'<xf fontId="0" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>'
                .'<xf fontId="0" fillId="5" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="right" vertical="top"/></xf>'
                .'<xf fontId="4" fillId="6" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>'
            .'</cellXfs>'
            .'</styleSheet>';

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new ZipArchive;
        $zip->open($file, ZipArchive::OVERWRITE);
        [$types, $sheets, $rels] = self::extraSheets($zip, $lists, $guide, $esc, $col);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.$types.'</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$esc($sheetName).'" sheetId="1" r:id="rId1"/>'.$sheets.'</sheets>'
            ."<definedNames><definedName name=\"_xlnm._FilterDatabase\" localSheetId=\"0\" hidden=\"1\">'".$esc($sheetName)."'!\$A\${$headerRow}:\${$last}\$".count($rows).'</definedName></definedNames></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'.$rels.'</Relationships>');
        $zip->addFromString('xl/styles.xml', $stylesXml);
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->close();
        $bytes = (string) file_get_contents($file);
        @unlink($file);

        return $bytes;
    }

    private static function validations(array $lists, int $headerRow, \Closure $col): string
    {
        $xml = '';
        $n = 0;
        foreach (array_values(array_keys($lists)) as $k => $ci) {
            $total = count($lists[$ci]['values']);
            if ($total === 0) {
                continue;
            }
            $n++;
            $c = $col($ci);
            $src = $col($k);
            $strict = $lists[$ci]['strict'] ? ' showErrorMessage="1" errorTitle="Valor no válido" error="Elige uno de los valores de la lista."' : '';
            $xml .= '<dataValidation type="list" allowBlank="1"'.$strict." sqref=\"{$c}".($headerRow + 1).":{$c}".($headerRow + 500)."\"><formula1>Listas!\${$src}\$2:\${$src}\$".($total + 1).'</formula1></dataValidation>';
        }

        return $n ? "<dataValidations count=\"{$n}\">{$xml}</dataValidations>" : '';
    }

    /** Hojas «Cómo llenar» y «Listas» de las plantillas. @return array{0: string, 1: string, 2: string} */
    private static function extraSheets(ZipArchive $zip, array $lists, array $guide, \Closure $esc, \Closure $col): array
    {
        $pages = [];
        if ($guide !== []) {
            $pages[] = ['Cómo llenar', $guide, [30, 16, 80]];
        }
        if ($lists !== []) {
            $cols = array_values($lists);
            $rows = [array_map(fn ($l) => $l['title'] ?? 'Lista', $cols)];
            for ($i = 0, $max = max(array_map(fn ($l) => count($l['values']), $cols)); $i < $max; $i++) {
                $rows[] = array_map(fn ($l) => $l['values'][$i] ?? '', $cols);
            }
            $pages[] = ['Listas', $rows, array_fill(0, count($cols), 32)];
        }
        $types = $sheets = $rels = '';
        foreach ($pages as $k => [$name, $rows, $widths]) {
            $n = $k + 2;
            $xml = '';
            foreach ($rows as $ri => $row) {
                $cells = '';
                foreach (array_values($row) as $ci => $v) {
                    $ref = $col($ci).($ri + 1);
                    $cells .= (string) $v === '' ? '' : "<c r=\"{$ref}\" t=\"inlineStr\" s=\"".($ri === 0 ? 3 : 4)."\"><is><t xml:space=\"preserve\">{$esc($v)}</t></is></c>";
                }
                $xml .= '<row r="'.($ri + 1)."\">{$cells}</row>";
            }
            $w = '';
            foreach ($widths as $ci => $width) {
                $w .= '<col min="'.($ci + 1).'" max="'.($ci + 1)."\" width=\"{$width}\" customWidth=\"1\"/>";
            }
            $zip->addFromString("xl/worksheets/sheet{$n}.xml", '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
                ."<cols>{$w}</cols><sheetData>{$xml}</sheetData></worksheet>");
            $types .= "<Override PartName=\"/xl/worksheets/sheet{$n}.xml\" ContentType=\"application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml\"/>";
            $sheets .= '<sheet name="'.$esc($name)."\" sheetId=\"{$n}\" r:id=\"rIdH{$n}\"/>";
            $rels .= "<Relationship Id=\"rIdH{$n}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet\" Target=\"worksheets/sheet{$n}.xml\"/>";
        }

        return [$types, $sheets, $rels];
    }
}
