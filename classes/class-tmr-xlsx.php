<?php
defined('ABSPATH') || exit;

/**
 * Minimal .xlsx writer (Office Open XML SpreadsheetML) built on PHP's own
 * ZipArchive — no vendor library. Strings are written inline (t="inlineStr")
 * as UTF-8, so Bangla text opens correctly in Excel, LibreOffice and Google
 * Sheets; numbers stay real numbers so the shop can sum and sort them.
 *
 * Usage:
 *   $x = new TMR_Xlsx();
 *   $x->add_sheet('অর্ডার', array('নং', 'টাকা'), array(array('1001', 2500)));
 *   $x->download('orders.xlsx');
 */
class TMR_Xlsx
{
    /** @var array<int,array{name:string,header:array,rows:array,widths:array}> */
    private $sheets = array();

    public static function supported()
    {
        return class_exists('ZipArchive');
    }

    /**
     * @param string $name   sheet tab name (trimmed to Excel's 31-char limit)
     * @param array  $header column titles
     * @param array  $rows   rows of cell values (int/float stay numeric)
     */
    public function add_sheet($name, array $header, array $rows)
    {
        $name = trim(preg_replace('/[\\\\\/\?\*\[\]:]/u', ' ', (string) $name));
        if ('' === $name) {
            $name = 'Sheet' . (count($this->sheets) + 1);
        }
        $name = function_exists('mb_substr') ? mb_substr($name, 0, 31) : substr($name, 0, 31);

        // Rough column widths from the longest value in each column.
        $widths = array();
        foreach (array_merge(array($header), $rows) as $row) {
            foreach (array_values($row) as $i => $value) {
                $len = function_exists('mb_strlen') ? mb_strlen((string) $value) : strlen((string) $value);
                $widths[$i] = max(isset($widths[$i]) ? $widths[$i] : 8, min(60, $len + 2));
            }
        }

        $this->sheets[] = array('name' => $name, 'header' => $header, 'rows' => $rows, 'widths' => $widths);
    }

    /**
     * Writes the workbook to a temp file and returns its path.
     *
     * @return string|WP_Error
     */
    public function save()
    {
        if (!self::supported()) {
            return new WP_Error('tmr_xlsx_zip', 'ZipArchive is not available on this server.');
        }
        if (empty($this->sheets)) {
            $this->add_sheet('Sheet1', array(), array());
        }

        if (!function_exists('wp_tempnam')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }
        $path = wp_tempnam('tmr-export.xlsx');
        $zip  = new ZipArchive();
        if (true !== $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE)) {
            return new WP_Error('tmr_xlsx_open', 'Could not create the Excel file.');
        }

        $zip->addFromString('[Content_Types].xml', $this->content_types());
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', $this->workbook());
        $zip->addFromString('xl/_rels/workbook.xml.rels', $this->workbook_rels());
        $zip->addFromString('xl/styles.xml', $this->styles());

        foreach ($this->sheets as $i => $sheet) {
            $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', $this->sheet_xml($sheet));
        }

        $zip->close();
        return $path;
    }

    /**
     * Sends the workbook to the browser as a download and ends the request.
     */
    public function download($filename)
    {
        $path = $this->save();
        if (is_wp_error($path)) {
            wp_die(esc_html($path->get_error_message()));
        }

        nocache_headers();
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($filename) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        wp_delete_file($path);
        exit;
    }

    private static function esc($value)
    {
        // Strip characters XML 1.0 forbids (control chars other than tab/newline/CR).
        $value = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', (string) $value);
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    private static function col($index)
    {
        $name = '';
        $index++;
        while ($index > 0) {
            $mod   = ($index - 1) % 26;
            $name  = chr(65 + $mod) . $name;
            $index = (int) (($index - $mod) / 26);
        }
        return $name;
    }

    private function cell($ref, $value, $style)
    {
        if (is_int($value) || is_float($value)) {
            return '<c r="' . $ref . '" s="' . $style . '"><v>' . $value . '</v></c>';
        }
        $value = (string) $value;
        if ('' === $value) {
            return '<c r="' . $ref . '" s="' . $style . '"/>';
        }
        return '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . self::esc($value) . '</t></is></c>';
    }

    private function sheet_xml(array $sheet)
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">';

        if (!empty($sheet['header'])) {
            $xml .= '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
        }

        if (!empty($sheet['widths'])) {
            $xml .= '<cols>';
            foreach ($sheet['widths'] as $i => $w) {
                $xml .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="' . (int) $w . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }

        $xml .= '<sheetData>';
        $r = 1;
        if (!empty($sheet['header'])) {
            $xml .= '<row r="1">';
            foreach (array_values($sheet['header']) as $c => $value) {
                $xml .= $this->cell(self::col($c) . '1', (string) $value, 1);
            }
            $xml .= '</row>';
            $r = 2;
        }
        foreach ($sheet['rows'] as $row) {
            $xml .= '<row r="' . $r . '">';
            foreach (array_values($row) as $c => $value) {
                $style = (is_int($value) || is_float($value)) ? 2 : 0;
                $xml .= $this->cell(self::col($c) . $r, $value, $style);
            }
            $xml .= '</row>';
            $r++;
        }
        $xml .= '</sheetData>';

        if (!empty($sheet['header']) && $r > 2) {
            $xml .= '<autoFilter ref="A1:' . self::col(count($sheet['header']) - 1) . ($r - 1) . '"/>';
        }

        return $xml . '</worksheet>';
    }

    private function content_types()
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        foreach (array_keys($this->sheets) as $i) {
            $xml .= '<Override PartName="/xl/worksheets/sheet' . ($i + 1) . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
        }
        return $xml . '</Types>';
    }

    private function workbook()
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
        $used = array();
        foreach ($this->sheets as $i => $sheet) {
            $name = $sheet['name'];
            $n = 2;
            while (isset($used[$name])) {
                $name = $sheet['name'] . ' ' . $n++;
            }
            $used[$name] = true;
            $xml .= '<sheet name="' . self::esc($name) . '" sheetId="' . ($i + 1) . '" r:id="rId' . ($i + 1) . '"/>';
        }
        return $xml . '</sheets></workbook>';
    }

    private function workbook_rels()
    {
        $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
        $count = count($this->sheets);
        for ($i = 1; $i <= $count; $i++) {
            $xml .= '<Relationship Id="rId' . $i . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $i . '.xml"/>';
        }
        $xml .= '<Relationship Id="rId' . ($count + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        return $xml . '</Relationships>';
    }

    /**
     * Style 0 = normal, 1 = bold header on a light fill, 2 = number "#,##0.##".
     */
    private function styles()
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.##"/></numFmts>'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFEFF4FB"/><bgColor indexed="64"/></patternFill></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }
}
