<?php
declare(strict_types=1);

/**
 * Small XLSX writer with embedded pictures (no external library, no ext-zip, no GD needed).
 * Only zlib (built into standard PHP) is used to compress the XML parts.
 */

/** Minimal ZIP writer that streams straight into a file, so large photos are not all held in memory. */
final class SimpleZip
{
    /** @var resource */
    private $fh;
    private array $central = [];
    private int $offset = 0;

    public function __construct(string $path)
    {
        $fh = fopen($path, 'wb');
        if ($fh === false) {
            throw new RuntimeException('Could not create the temporary export file.');
        }
        $this->fh = $fh;
    }

    public function add(string $name, string $data, bool $compress = true): void
    {
        $crc    = crc32($data);
        $usize  = strlen($data);
        $method = 0;
        if ($compress) {
            $data   = (string)gzdeflate($data, 6);
            $method = 8;
        }
        $csize = strlen($data);
        $d     = getdate();
        $time  = ($d['hours'] << 11) | ($d['minutes'] << 5) | ($d['seconds'] >> 1);
        $date  = (($d['year'] - 1980) << 9) | ($d['mon'] << 5) | $d['mday'];

        $local = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, $method, $time, $date, $crc, $csize, $usize, strlen($name), 0) . $name;
        fwrite($this->fh, $local);
        fwrite($this->fh, $data);
        $this->central[] = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, $method, $time, $date, $crc, $csize, $usize,
            strlen($name), 0, 0, 0, 0, 0, $this->offset) . $name;
        $this->offset += strlen($local) + $csize;
    }

    public function close(): void
    {
        $dir = implode('', $this->central);
        $n   = count($this->central);
        fwrite($this->fh, $dir . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($dir), $this->offset, 0));
        fclose($this->fh);
    }
}

/**
 * Cell styles: 0 default, 1 title, 2 header, 3 bordered text (top-left), 4 bordered text (bottom-centre, link),
 * 5 bold, 6 link, 7 muted.
 */
final class XlsxSheet
{
    public array $rows = [];       // [row => [col => [text, style]]]
    public array $heights = [];    // [row => points]
    public array $widths = [];     // [col => characters]
    public array $merges = [];
    public array $links = [];      // [cellRef => internal location]
    public array $externalLinks = []; // [cellRef => external URL]
    public array $images = [];     // [path, col, row (0-based), width px, height px, link|null]
    public int $freezeRows = 0;

    public function __construct(public string $name) {}

    public function set(int $row, int $col, string $text, int $style = 0): void
    {
        $this->rows[$row][$col] = [$text, $style];
    }

    public static function ref(int $row, int $col): string   // 1-based
    {
        $letters = '';
        while ($col > 0) {
            $m       = ($col - 1) % 26;
            $letters = chr(65 + $m) . $letters;
            $col     = intdiv($col - 1, 26);
        }
        return $letters . $row;
    }
}

function xlsx_xml(string $s): string
{
    $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    $s = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $s) ?? '';
    return htmlspecialchars($s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** @param XlsxSheet[] $sheets */
function xlsx_write(string $path, array $sheets): void
{
    $head = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
    $rel  = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
    $prel = 'http://schemas.openxmlformats.org/package/2006/relationships';

    $zip      = new SimpleZip($path);
    $media    = [];   // source path => file name inside xl/media (a picture used twice is stored once)
    $types    = '';
    $bookList = '';
    $bookRels = '';

    foreach ($sheets as $i => $sheet) {
        $n = $i + 1;
        $bookList .= '<sheet name="' . xlsx_xml($sheet->name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
        $bookRels .= '<Relationship Id="rId' . $n . '" Type="' . $rel . '/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
        $types    .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';

        $xml = $head . '<worksheet xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheetViews><sheetView workbookViewId="0">';
        if ($sheet->freezeRows > 0) {
            $xml .= '<pane ySplit="' . $sheet->freezeRows . '" topLeftCell="A' . ($sheet->freezeRows + 1) . '" activePane="bottomLeft" state="frozen"/>';
        }
        $xml .= '</sheetView></sheetViews><sheetFormatPr defaultRowHeight="15"/>';
        if ($sheet->widths) {
            ksort($sheet->widths);
            $xml .= '<cols>';
            foreach ($sheet->widths as $c => $w) {
                $xml .= '<col min="' . $c . '" max="' . $c . '" width="' . $w . '" customWidth="1"/>';
            }
            $xml .= '</cols>';
        }
        $xml .= '<sheetData>';
        $rowNos = array_unique(array_merge(array_keys($sheet->rows), array_keys($sheet->heights)));
        sort($rowNos);
        foreach ($rowNos as $r) {
            $xml .= '<row r="' . $r . '"' . (isset($sheet->heights[$r]) ? ' ht="' . $sheet->heights[$r] . '" customHeight="1"' : '') . '>';
            $cells = $sheet->rows[$r] ?? [];
            ksort($cells);
            foreach ($cells as $c => [$text, $style]) {
                // Inline strings are never evaluated as formulas, so student input is safe
                $xml .= '<c r="' . XlsxSheet::ref($r, $c) . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . xlsx_xml($text) . '</t></is></c>';
            }
            $xml .= '</row>';
        }
        $xml .= '</sheetData>';
        if ($sheet->merges) {
            $xml .= '<mergeCells count="' . count($sheet->merges) . '">';
            foreach ($sheet->merges as $m) { $xml .= '<mergeCell ref="' . $m . '"/>'; }
            $xml .= '</mergeCells>';
        }
        if ($sheet->links || $sheet->externalLinks) {
            $xml .= '<hyperlinks>';
            foreach ($sheet->links as $ref => $loc) {
                $xml .= '<hyperlink ref="' . $ref . '" location="' . xlsx_xml($loc) . '"/>';
            }
            foreach ($sheet->externalLinks as $ref => $target) {
                $xml .= '<hyperlink ref="' . $ref . '" r:id="rIdExt' . count(array_slice(array_keys($sheet->externalLinks), 0, array_search($ref, array_keys($sheet->externalLinks), true) + 1)) . '"/>';
            }
            $xml .= '</hyperlinks>';
        }
        $xml .= '<pageMargins left="0.4" right="0.4" top="0.5" bottom="0.5" header="0.2" footer="0.2"/>'
              . '<pageSetup orientation="landscape" fitToHeight="0"/>';
        if ($sheet->images) {
            $xml .= '<drawing r:id="rId1"/>';
        }
        $zip->add('xl/worksheets/sheet' . $n . '.xml', $xml . '</worksheet>');

        $sheetRels = '';
        foreach (array_values($sheet->externalLinks) as $idx => $target) {
            $sheetRels .= '<Relationship Id="rIdExt' . ($idx + 1) . '" Type="' . $rel . '/hyperlink" Target="' . xlsx_xml($target) . '" TargetMode="External"/>';
        }
        if ($sheet->images) {
            $sheetRels .= '<Relationship Id="rId1" Type="' . $rel . '/drawing" Target="../drawings/drawing' . $n . '.xml"/>';
        }
        if ($sheetRels !== '') {
            $zip->add('xl/worksheets/_rels/sheet' . $n . '.xml.rels', $head . '<Relationships xmlns="' . $prel . '">' . $sheetRels . '</Relationships>');
        }
        if (!$sheet->images) {
            continue;
        }
        $types .= '<Override PartName="/xl/drawings/drawing' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';

        $draw = $head . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing"'
              . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="' . $rel . '">';
        $drels = '';
        $imgRid = [];
        $linkRid = [];
        $rid = 0;
        foreach ($sheet->images as $k => [$src, $col, $row, $w, $h, $link]) {
            if (!isset($media[$src])) {
                $ext  = (@getimagesize($src)['mime'] ?? '') === 'image/png' ? 'png' : 'jpeg';
                $name = 'image' . (count($media) + 1) . '.' . $ext;
                $zip->add('xl/media/' . $name, (string)file_get_contents($src), false);
                $media[$src] = $name;
            }
            if (!isset($imgRid[$src])) {
                $imgRid[$src] = 'rId' . (++$rid);
                $drels .= '<Relationship Id="' . $imgRid[$src] . '" Type="' . $rel . '/image" Target="../media/' . $media[$src] . '"/>';
            }
            $click = '';
            if ($link !== null) {
                if (!isset($linkRid[$link])) {
                    $linkRid[$link] = 'rId' . (++$rid);
                    $drels .= '<Relationship Id="' . $linkRid[$link] . '" Type="' . $rel . '/hyperlink" Target="#' . xlsx_xml($link) . '"/>';
                }
                $click = '<a:hlinkClick r:id="' . $linkRid[$link] . '"/>';
            }
            $cx = $w * 9525;
            $cy = $h * 9525;
            $draw .= '<xdr:oneCellAnchor><xdr:from><xdr:col>' . $col . '</xdr:col><xdr:colOff>47625</xdr:colOff>'
                . '<xdr:row>' . $row . '</xdr:row><xdr:rowOff>47625</xdr:rowOff></xdr:from>'
                . '<xdr:ext cx="' . $cx . '" cy="' . $cy . '"/><xdr:pic><xdr:nvPicPr>'
                . '<xdr:cNvPr id="' . ($k + 2) . '" name="Picture ' . ($k + 1) . '">' . $click . '</xdr:cNvPr><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr>'
                . '</xdr:nvPicPr><xdr:blipFill><a:blip r:embed="' . $imgRid[$src] . '"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
                . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>'
                . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr></xdr:pic><xdr:clientData/></xdr:oneCellAnchor>';
        }
        $zip->add('xl/drawings/drawing' . $n . '.xml', $draw . '</xdr:wsDr>');
        $zip->add('xl/drawings/_rels/drawing' . $n . '.xml.rels', $head . '<Relationships xmlns="' . $prel . '">' . $drels . '</Relationships>');
    }

    $border = '<border><left style="thin"><color rgb="FFBBBBBB"/></left><right style="thin"><color rgb="FFBBBBBB"/></right>'
            . '<top style="thin"><color rgb="FFBBBBBB"/></top><bottom style="thin"><color rgb="FFBBBBBB"/></bottom><diagonal/></border>';
    $styles = $head . '<styleSheet xmlns="' . $main . '">'
        . '<fonts count="6">'
        . '<font><sz val="11"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="16"/><color rgb="FF7A1F1F"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font>'
        . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
        . '<font><u/><sz val="11"/><color rgb="FF0563C1"/><name val="Calibri"/></font>'
        . '<font><i/><sz val="10"/><color rgb="FF666666"/><name val="Calibri"/></font>'
        . '</fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
        . '<fill><patternFill patternType="solid"><fgColor rgb="FF7A1F1F"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border>' . $border . '</borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="8">'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="2" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="4" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="bottom" wrapText="1"/></xf>'
        . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '<xf numFmtId="0" fontId="5" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
        . '</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    $zip->add('xl/styles.xml', $styles);

    $styleRid = 'rId' . (count($sheets) + 1);
    $zip->add('xl/workbook.xml', $head . '<workbook xmlns="' . $main . '" xmlns:r="' . $rel . '"><sheets>' . $bookList . '</sheets></workbook>');
    $zip->add('xl/_rels/workbook.xml.rels', $head . '<Relationships xmlns="' . $prel . '">' . $bookRels
        . '<Relationship Id="' . $styleRid . '" Type="' . $rel . '/styles" Target="styles.xml"/></Relationships>');
    $zip->add('_rels/.rels', $head . '<Relationships xmlns="' . $prel . '"><Relationship Id="rId1" Type="' . $rel . '/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->add('[Content_Types].xml', $head . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Default Extension="jpeg" ContentType="image/jpeg"/><Default Extension="png" ContentType="image/png"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
        . $types . '</Types>');
    $zip->close();
}
