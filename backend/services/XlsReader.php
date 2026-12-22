<?php

namespace Mdash\Services;

require_once MDASH_BACKEND_ROOT . '/access/UploadGuard.php';

/**
 * Pure-PHP Spreadsheet Reader supporting:
 * - Legacy Microsoft Excel .xls (OLE2 BIFF8 / BIFF5)
 * - Modern Excel .xlsx (Office Open XML)
 * - SpreadsheetML 2003 XML (.xls)
 * - HTML-table exports (.xls)
 * - Delimited text (.csv / .tsv / .txt)
 */
class XlsReader
{
    private const OLE_MAGIC = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";
    private const ENDOFCHAIN = 0xFFFFFFFE;
    private const FREESECT = 0xFFFFFFFF;
    private const MAX_SAFE_CELLS = 200000;

    /**
     * Reads a spreadsheet file into a 2D array of string cell values for the requested sheet.
     *
     * @return array{
     *   format: string,
     *   sheets: array<int, array{index: int, name: string}>,
     *   selected_sheet: int,
     *   rows: array<int, array<int, string>>
     * }
     */
    public static function readSpreadsheetMatrix(string $filePath, string $ext, int $sheetIndex = 0): array
    {
        $raw = @file_get_contents($filePath);
        if ($raw === false || $raw === '') {
            throw new \InvalidArgumentException('Uploaded spreadsheet file is empty or unreadable.');
        }

        $extLower = strtolower(trim($ext));

        // 1. ZIP / OOXML (.xlsx or .xlsx renamed as .xls)
        if (substr($raw, 0, 4) === "PK\x03\x04" || $extLower === 'xlsx') {
            return self::readXlsx($filePath, $sheetIndex);
        }

        // 2. OLE2 Binary Compound Document (.xls BIFF8 / BIFF5)
        if (substr($raw, 0, 8) === self::OLE_MAGIC) {
            return self::readOleBiffXls($raw, $sheetIndex);
        }

        // 3. SpreadsheetML 2003 XML or HTML-table saved as .xls
        $trimmed = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', substr($raw, 0, 8192)) ?? substr($raw, 0, 8192));
        if (stripos($trimmed, '<workbook') !== false || (stripos($trimmed, '<?xml') === 0 && stripos($raw, '<Workbook') !== false)) {
            return self::readSpreadsheetMlXml($raw, $sheetIndex);
        }
        if (stripos($trimmed, '<html') !== false || stripos($trimmed, '<table') !== false || preg_match('/^<!doctype\s+html/i', $trimmed)) {
            return self::readHtmlTable($raw);
        }

        // 4. Delimited text fallback (CSV / TSV / TXT or CSV renamed as .xls)
        if (strpos(substr($raw, 0, 4096), "\0") !== false) {
            throw new \InvalidArgumentException('Unable to parse binary spreadsheet. Please save as .xls (Excel 97-2003), .xlsx, or .csv.');
        }

        return self::readCsvText($filePath, $raw);
    }

    /**
     * Reads Office Open XML (.xlsx) workbook via ZipArchive + safe SimpleXML.
     */
    private static function readXlsx(string $filePath, int $sheetIndex): array
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('PHP ZipArchive extension is required to read .xlsx files.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new \InvalidArgumentException('Unable to open uploaded Excel (.xlsx) workbook.');
        }

        $sharedStrings = [];
        $ssXml = $zip->getFromName('xl/sharedStrings.xml');
        if ($ssXml !== false) {
            $sx = mdash_safe_load_xml((string)$ssXml);
            if ($sx !== null) {
                foreach ($sx->si as $si) {
                    if (isset($si->t)) {
                        $sharedStrings[] = (string)$si->t;
                    } else {
                        $buf = '';
                        foreach ($si->r as $r) {
                            $buf .= (string)$r->t;
                        }
                        $sharedStrings[] = $buf;
                    }
                }
            }
        }

        $sheets = [];
        $sheetTargets = [];
        $wbXml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');

        $relMap = [];
        if ($relsXml !== false) {
            $rx = mdash_safe_load_xml((string)$relsXml);
            if ($rx !== null) {
                foreach ($rx->Relationship as $rel) {
                    $rid = (string)$rel['Id'];
                    $target = ltrim((string)$rel['Target'], '/');
                    if (strpos($target, 'xl/') !== 0) {
                        $target = 'xl/' . ltrim($target, './');
                    }
                    $relMap[$rid] = $target;
                }
            }
        }

        if ($wbXml !== false) {
            $wx = mdash_safe_load_xml((string)$wbXml);
            if ($wx !== null && isset($wx->sheets->sheet)) {
                $idx = 0;
                foreach ($wx->sheets->sheet as $sh) {
                    $name = trim((string)($sh['name'] ?? ('Sheet' . ($idx + 1))));
                    $rAttrs = $sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                    $rid = $rAttrs ? (string)$rAttrs['id'] : '';
                    $target = $relMap[$rid] ?? ('xl/worksheets/sheet' . ($idx + 1) . '.xml');
                    $sheets[] = ['index' => $idx, 'name' => $name];
                    $sheetTargets[$idx] = $target;
                    $idx++;
                }
            }
        }

        if (empty($sheets)) {
            $sheets[] = ['index' => 0, 'name' => 'Sheet1'];
            $sheetTargets[0] = 'xl/worksheets/sheet1.xml';
        }

        $selectedSheet = ($sheetIndex >= 0 && isset($sheetTargets[$sheetIndex])) ? $sheetIndex : 0;
        $targetPath = $sheetTargets[$selectedSheet] ?? 'xl/worksheets/sheet1.xml';
        $sheetXml = $zip->getFromName($targetPath);
        if ($sheetXml === false && $targetPath !== 'xl/worksheets/sheet1.xml') {
            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            $selectedSheet = 0;
        }
        $zip->close();

        if ($sheetXml === false) {
            throw new \InvalidArgumentException('Worksheet data not found inside .xlsx workbook.');
        }

        $xml = mdash_safe_load_xml((string)$sheetXml);
        if ($xml === null || !isset($xml->sheetData)) {
            throw new \InvalidArgumentException('Unable to parse .xlsx worksheet XML safely.');
        }

        $rows = [];
        $cellCount = 0;
        foreach ($xml->sheetData->row as $rowNode) {
            $rowArr = [];
            $nextCol = 0;
            foreach ($rowNode->c as $cell) {
                $ref = (string)$cell['r'];
                $colIdx = $ref !== '' ? self::colLettersToIndex($ref) : $nextCol;
                $nextCol = $colIdx + 1;

                $type = (string)$cell['t'];
                $val = '';
                if ($type === 's') {
                    $sIdx = (int)$cell->v;
                    $val = $sharedStrings[$sIdx] ?? '';
                } elseif ($type === 'inlineStr') {
                    if (isset($cell->is->t)) {
                        $val = (string)$cell->is->t;
                    } elseif (isset($cell->is->r)) {
                        $buf = '';
                        foreach ($cell->is->r as $run) {
                            $buf .= (string)$run->t;
                        }
                        $val = $buf;
                    }
                } elseif ($type === 'b') {
                    $val = ((string)$cell->v === '1') ? 'TRUE' : 'FALSE';
                } elseif ($type === 'e') {
                    $val = '';
                } else {
                    $val = isset($cell->v) ? (string)$cell->v : '';
                }
                $rowArr[$colIdx] = self::cleanCellString($val);
                if (++$cellCount > self::MAX_SAFE_CELLS) {
                    break 2;
                }
            }
            if (self::rowHasContent($rowArr)) {
                $rows[] = self::denseRow($rowArr);
            }
        }

        return [
            'format'         => 'xlsx',
            'sheets'         => $sheets,
            'selected_sheet' => $selectedSheet,
            'rows'           => $rows,
        ];
    }

    /**
     * Reads legacy binary Microsoft Excel .xls (OLE2 Compound Document + BIFF8/BIFF5).
     */
    private static function readOleBiffXls(string $data, int $sheetIndex): array
    {
        $len = strlen($data);
        if ($len < 512) {
            throw new \InvalidArgumentException('Invalid .xls file (header too short).');
        }

        $sectorShift = unpack('v', substr($data, 30, 2))[1];
        $miniSectorShift = unpack('v', substr($data, 32, 2))[1];
        if ($sectorShift < 7 || $sectorShift > 16 || $miniSectorShift < 3 || $miniSectorShift > $sectorShift) {
            throw new \InvalidArgumentException('Corrupted .xls sector geometry.');
        }
        $sectorSize = 1 << $sectorShift;
        $miniSectorSize = 1 << $miniSectorShift;

        $fatSectorCount = unpack('V', substr($data, 44, 4))[1];
        $firstDirSector = unpack('V', substr($data, 48, 4))[1];
        $miniStreamCutoff = unpack('V', substr($data, 56, 4))[1];
        $firstMiniFatSector = unpack('V', substr($data, 60, 4))[1];
        $miniFatSectorCount = unpack('V', substr($data, 64, 4))[1];
        $firstDifatSector = unpack('V', substr($data, 68, 4))[1];
        $difatSectorCount = unpack('V', substr($data, 72, 4))[1];

        $readSector = static function (int $sid) use (&$data, $len, $sectorSize): string {
            $offset = ($sid + 1) * $sectorSize;
            if ($sid < 0 || $offset < 0 || $offset >= $len) {
                return '';
            }
            return substr($data, $offset, $sectorSize);
        };

        // 1. Collect FAT sector IDs (109 inline + DIFAT chain)
        $difatEntries = array_values(unpack('V109', substr($data, 76, 436)));
        $fatSids = [];
        foreach ($difatEntries as $sid) {
            if ($sid !== self::FREESECT && $sid < self::ENDOFCHAIN) {
                $fatSids[] = $sid;
            }
        }
        if ($difatSectorCount > 0 && $firstDifatSector < self::ENDOFCHAIN) {
            $curr = $firstDifatSector;
            $seen = [];
            $entriesPerDifat = intdiv($sectorSize, 4) - 1;
            for ($step = 0; $step < $difatSectorCount && $curr < self::ENDOFCHAIN && !isset($seen[$curr]); $step++) {
                $seen[$curr] = true;
                $sec = $readSector($curr);
                if (strlen($sec) < $sectorSize) {
                    break;
                }
                $vals = array_values(unpack('V*', $sec));
                for ($i = 0; $i < $entriesPerDifat; $i++) {
                    if (isset($vals[$i]) && $vals[$i] !== self::FREESECT && $vals[$i] < self::ENDOFCHAIN) {
                        $fatSids[] = $vals[$i];
                    }
                }
                $curr = $vals[$entriesPerDifat] ?? self::ENDOFCHAIN;
            }
        }
        if ($fatSectorCount > 0 && count($fatSids) > $fatSectorCount) {
            $fatSids = array_slice($fatSids, 0, $fatSectorCount);
        }

        // 2. Build FAT lookup table
        $fat = [];
        foreach ($fatSids as $fsid) {
            $sec = $readSector($fsid);
            if ($sec === '') {
                continue;
            }
            $entries = unpack('V*', $sec);
            foreach ($entries as $v) {
                $fat[] = $v;
            }
        }
        if (empty($fat)) {
            throw new \InvalidArgumentException('Invalid .xls FAT allocation table.');
        }

        $maxChainSteps = max(16, intdiv($len, $sectorSize) + 8);
        $readChain = static function (int $startSid) use (&$fat, $readSector, $maxChainSteps): string {
            if ($startSid < 0 || $startSid >= self::ENDOFCHAIN) {
                return '';
            }
            $out = '';
            $curr = $startSid;
            $seen = [];
            $steps = 0;
            while ($curr >= 0 && $curr < self::ENDOFCHAIN && !isset($seen[$curr]) && $steps < $maxChainSteps) {
                $seen[$curr] = true;
                $out .= $readSector($curr);
                $curr = $fat[$curr] ?? self::ENDOFCHAIN;
                $steps++;
            }
            return $out;
        };

        // 3. Parse OLE Directory Entries
        $dirBytes = $readChain($firstDirSector);
        $dirLen = strlen($dirBytes);
        $rootEntry = null;
        $workbookEntry = null;
        $bookEntry = null;

        for ($off = 0; $off + 128 <= $dirLen; $off += 128) {
            $entry = substr($dirBytes, $off, 128);
            $type = ord($entry[66]);
            if ($type === 0) {
                continue;
            }
            $nameBytesLen = unpack('v', substr($entry, 64, 2))[1];
            $rawName = $nameBytesLen >= 2 ? substr($entry, 0, min(64, $nameBytesLen - 2)) : '';
            $name = self::convertEncoding($rawName, 'UTF-16LE');
            $startSec = unpack('V', substr($entry, 116, 4))[1];
            $streamSize = unpack('V', substr($entry, 120, 4))[1];
            $meta = [
                'name'  => $name,
                'type'  => $type,
                'start' => $startSec,
                'size'  => $streamSize,
            ];
            if ($type === 5 && $rootEntry === null) {
                $rootEntry = $meta;
            } elseif ($type === 2) {
                if (strcasecmp($name, 'Workbook') === 0) {
                    $workbookEntry = $meta;
                } elseif (strcasecmp($name, 'Book') === 0) {
                    $bookEntry = $meta;
                }
            }
        }

        $targetEntry = $workbookEntry ?? $bookEntry;
        if ($targetEntry === null) {
            throw new \InvalidArgumentException('No Excel Workbook stream found inside .xls file (encrypted or non-Excel OLE document).');
        }

        // 4. Extract Workbook stream (either regular FAT chain or MiniStream)
        $wbStream = '';
        if ($targetEntry['size'] < $miniStreamCutoff && $rootEntry !== null && $firstMiniFatSector < self::ENDOFCHAIN) {
            $miniStream = $readChain($rootEntry['start']);
            $miniFatRaw = $readChain($firstMiniFatSector);
            $miniFat = $miniFatRaw !== '' ? array_values(unpack('V*', $miniFatRaw)) : [];
            $curr = $targetEntry['start'];
            $seen = [];
            $maxMini = max(16, intdiv(strlen($miniStream), $miniSectorSize) + 8);
            $steps = 0;
            while ($curr >= 0 && $curr < self::ENDOFCHAIN && !isset($seen[$curr]) && $steps < $maxMini) {
                $seen[$curr] = true;
                $wbStream .= substr($miniStream, $curr * $miniSectorSize, $miniSectorSize);
                $curr = $miniFat[$curr] ?? self::ENDOFCHAIN;
                $steps++;
            }
            if ($miniFatSectorCount === 0 && $wbStream === '') {
                $wbStream = $readChain($targetEntry['start']);
            }
        } else {
            $wbStream = $readChain($targetEntry['start']);
        }

        if ($targetEntry['size'] > 0 && strlen($wbStream) > $targetEntry['size']) {
            $wbStream = substr($wbStream, 0, $targetEntry['size']);
        }
        if (strlen($wbStream) < 8) {
            throw new \InvalidArgumentException('Empty Workbook stream in .xls file.');
        }

        return self::parseBiffWorkbook($wbStream, $sheetIndex);
    }

    /**
     * Parses BIFF8/BIFF5 Workbook globals + selected worksheet substream.
     */
    private static function parseBiffWorkbook(string $stream, int $sheetIndex): array
    {
        $len = strlen($stream);
        $pos = 0;
        $codepage = 'Windows-1252';
        $biffVersion = 0x0600;
        $sheets = [];
        $sst = [];
        $globalsDone = false;

        // Pass 1: Workbook Globals
        while ($pos + 4 <= $len) {
            $hdr = unpack('vid/vlen', substr($stream, $pos, 4));
            $recId = $hdr['id'];
            $recLen = $hdr['len'];
            $pos += 4;
            if ($pos + $recLen > $len) {
                break;
            }
            $payload = substr($stream, $pos, $recLen);
            $pos += $recLen;

            // Collect CONTINUE (0x003C) segments separately for SST or concatenated for other records
            $continuations = [];
            while ($pos + 4 <= $len) {
                $nextHdr = unpack('vid/vlen', substr($stream, $pos, 4));
                if ($nextHdr['id'] !== 0x003C) {
                    break;
                }
                $pos += 4;
                if ($pos + $nextHdr['len'] > $len) {
                    break;
                }
                $continuations[] = substr($stream, $pos, $nextHdr['len']);
                $pos += $nextHdr['len'];
            }

            if ($recId === 0x0809 && strlen($payload) >= 4) {
                $biffVersion = unpack('v', substr($payload, 0, 2))[1];
            } elseif ($recId === 0x002F) {
                // FILEPASS: workbook is encrypted
                throw new \InvalidArgumentException('Password-protected / encrypted .xls files cannot be imported. Please save an unencrypted copy.');
            } elseif ($recId === 0x0042 && strlen($payload) >= 2) {
                $cp = unpack('v', substr($payload, 0, 2))[1];
                $codepage = self::codepageToCharset($cp);
            } elseif ($recId === 0x0085 && strlen($payload) >= 6) {
                // BOUNDSHEET
                $full = $payload . implode('', $continuations);
                $bsOffset = unpack('V', substr($full, 0, 4))[1];
                $bsFlags = unpack('v', substr($full, 4, 2))[1];
                $sheetType = ($bsFlags >> 8) & 0xFF;
                if ($sheetType === 0) {
                    $nameLen = ord($full[6]);
                    if ($biffVersion >= 0x0600 && strlen($full) >= 8) {
                        $opt = ord($full[7]);
                        $isUtf16 = ($opt & 0x01) !== 0;
                        $rawName = $isUtf16 ? substr($full, 8, $nameLen * 2) : substr($full, 8, $nameLen);
                        $sheetName = self::convertEncoding($rawName, $isUtf16 ? 'UTF-16LE' : $codepage);
                    } else {
                        $sheetName = self::convertEncoding(substr($full, 7, $nameLen), $codepage);
                    }
                    $sheets[] = [
                        'index'  => count($sheets),
                        'name'   => trim($sheetName) !== '' ? trim($sheetName) : ('Sheet' . (count($sheets) + 1)),
                        'offset' => $bsOffset,
                    ];
                }
            } elseif ($recId === 0x00FC) {
                // SST (Shared String Table)
                $sst = self::parseBiffSst(array_merge([$payload], $continuations), $codepage);
            } elseif ($recId === 0x000A) {
                $globalsDone = true;
                break;
            }
        }

        if (empty($sheets)) {
            if ($globalsDone && $pos < $len) {
                $sheets[] = ['index' => 0, 'name' => 'Sheet1', 'offset' => $pos];
            } else {
                throw new \InvalidArgumentException('No worksheet found in .xls file.');
            }
        }

        $selectedSheet = ($sheetIndex >= 0 && isset($sheets[$sheetIndex])) ? $sheetIndex : 0;
        $wsPos = (int)$sheets[$selectedSheet]['offset'];
        if ($wsPos < 0 || $wsPos >= $len) {
            $wsPos = $pos;
        }

        // Pass 2: Worksheet Substream
        $grid = [];
        $lastFormulaCell = null;
        $cellCount = 0;

        while ($wsPos + 4 <= $len) {
            $hdr = unpack('vid/vlen', substr($stream, $wsPos, 4));
            $recId = $hdr['id'];
            $recLen = $hdr['len'];
            $wsPos += 4;
            if ($wsPos + $recLen > $len) {
                break;
            }
            $payload = substr($stream, $wsPos, $recLen);
            $wsPos += $recLen;

            while ($wsPos + 4 <= $len) {
                $nextHdr = unpack('vid/vlen', substr($stream, $wsPos, 4));
                if ($nextHdr['id'] !== 0x003C) {
                    break;
                }
                $wsPos += 4;
                if ($wsPos + $nextHdr['len'] > $len) {
                    break;
                }
                $payload .= substr($stream, $wsPos, $nextHdr['len']);
                $wsPos += $nextHdr['len'];
            }

            if ($recId === 0x000A) {
                break;
            }

            if ($recId === 0x00FD && strlen($payload) >= 10) {
                // LABELSST
                $u = unpack('vrow/vcol/vxf/Vsst', substr($payload, 0, 10));
                $grid[$u['row']][$u['col']] = self::cleanCellString($sst[$u['sst']] ?? '');
                $lastFormulaCell = null;
                if (++$cellCount > self::MAX_SAFE_CELLS) break;
            } elseif (($recId === 0x0204 || $recId === 0x00D6) && strlen($payload) >= 8) {
                // LABEL / RSTRING
                $u = unpack('vrow/vcol/vxf/vslen', substr($payload, 0, 8));
                $val = self::decodeBiffShortOrLongString(substr($payload, 6), $biffVersion >= 0x0600, $codepage);
                $grid[$u['row']][$u['col']] = self::cleanCellString($val);
                $lastFormulaCell = null;
                if (++$cellCount > self::MAX_SAFE_CELLS) break;
            } elseif ($recId === 0x0203 && strlen($payload) >= 14) {
                // NUMBER (IEEE-754 float64)
                $u = unpack('vrow/vcol/vxf', substr($payload, 0, 6));
                $num = unpack('d', substr($payload, 6, 8))[1];
                $grid[$u['row']][$u['col']] = self::formatBiffNumber($num);
                $lastFormulaCell = null;
                if (++$cellCount > self::MAX_SAFE_CELLS) break;
            } elseif ($recId === 0x027E && strlen($payload) >= 10) {
                // RK
                $u = unpack('vrow/vcol/vxf/Vrk', substr($payload, 0, 10));
                $grid[$u['row']][$u['col']] = self::formatBiffNumber(self::decodeRk($u['rk']));
                $lastFormulaCell = null;
                if (++$cellCount > self::MAX_SAFE_CELLS) break;
            } elseif ($recId === 0x00BD && strlen($payload) >= 6) {
                // MULRK
                $row = unpack('v', substr($payload, 0, 2))[1];
                $firstCol = unpack('v', substr($payload, 2, 2))[1];
                $rkPairsCount = intdiv(strlen($payload) - 6, 6);
                for ($k = 0; $k < $rkPairsCount; $k++) {
                    $rkVal = unpack('V', substr($payload, 4 + ($k * 6) + 2, 4))[1];
                    $grid[$row][$firstCol + $k] = self::formatBiffNumber(self::decodeRk($rkVal));
                    if (++$cellCount > self::MAX_SAFE_CELLS) break 2;
                }
                $lastFormulaCell = null;
            } elseif ($recId === 0x0205 && strlen($payload) >= 8) {
                // BOOLERR
                $u = unpack('vrow/vcol/vxf/Cval/Cerr', substr($payload, 0, 8));
                if ($u['err'] === 0) {
                    $grid[$u['row']][$u['col']] = $u['val'] ? 'TRUE' : 'FALSE';
                }
                $lastFormulaCell = null;
            } elseif ($recId === 0x0006 && strlen($payload) >= 14) {
                // FORMULA cached value
                $u = unpack('vrow/vcol/vxf', substr($payload, 0, 6));
                $res8 = substr($payload, 6, 8);
                $lastFormulaCell = null;
                if (substr($res8, 6, 2) === "\xFF\xFF") {
                    $kind = ord($res8[0]);
                    if ($kind === 0) {
                        // Cached string follows in STRING (0x0207) record
                        $lastFormulaCell = [$u['row'], $u['col']];
                    } elseif ($kind === 1) {
                        $grid[$u['row']][$u['col']] = ord($res8[2]) ? 'TRUE' : 'FALSE';
                    }
                } else {
                    $num = unpack('d', $res8)[1];
                    $grid[$u['row']][$u['col']] = self::formatBiffNumber($num);
                }
                if (++$cellCount > self::MAX_SAFE_CELLS) break;
            } elseif ($recId === 0x0207 && $lastFormulaCell !== null && strlen($payload) >= 3) {
                // STRING (cached formula string)
                $val = self::decodeBiffShortOrLongString($payload, $biffVersion >= 0x0600, $codepage);
                $grid[$lastFormulaCell[0]][$lastFormulaCell[1]] = self::cleanCellString($val);
                $lastFormulaCell = null;
            } else {
                $lastFormulaCell = null;
            }
        }

        ksort($grid);
        $rows = [];
        foreach ($grid as $rowMap) {
            if (self::rowHasContent($rowMap)) {
                $rows[] = self::denseRow($rowMap);
            }
        }

        $publicSheets = array_map(static fn($s) => ['index' => $s['index'], 'name' => $s['name']], $sheets);

        return [
            'format'         => 'xls',
            'sheets'         => $publicSheets,
            'selected_sheet' => $selectedSheet,
            'rows'           => $rows,
        ];
    }

    /**
     * Parses BIFF8 Shared String Table (SST) across CONTINUE record boundaries.
     */
    private static function parseBiffSst(array $chunks, string $codepage): array
    {
        if (empty($chunks) || strlen($chunks[0]) < 8) {
            return [];
        }
        $totalUnique = unpack('V', substr($chunks[0], 4, 4))[1];
        $totalUnique = min($totalUnique, 200000);

        $cIdx = 0;
        $cPos = 8;
        $chunkCount = count($chunks);

        $ensureBytes = static function (int $needed) use (&$chunks, &$cIdx, &$cPos, $chunkCount): bool {
            while ($cIdx < $chunkCount && $cPos >= strlen($chunks[$cIdx])) {
                $cIdx++;
                $cPos = 0;
            }
            return $cIdx < $chunkCount && ($cPos + $needed) <= strlen($chunks[$cIdx]);
        };

        $readRaw = static function (int $n) use (&$chunks, &$cIdx, &$cPos, $chunkCount): string {
            $out = '';
            $rem = $n;
            while ($rem > 0 && $cIdx < $chunkCount) {
                $avail = strlen($chunks[$cIdx]) - $cPos;
                if ($avail <= 0) {
                    $cIdx++;
                    $cPos = 0;
                    continue;
                }
                $take = min($rem, $avail);
                $out .= substr($chunks[$cIdx], $cPos, $take);
                $cPos += $take;
                $rem -= $take;
            }
            return $out;
        };

        $skipRaw = static function (int $n) use ($readRaw): void {
            if ($n > 0) {
                $readRaw($n);
            }
        };

        $strings = [];
        for ($i = 0; $i < $totalUnique; $i++) {
            if (!$ensureBytes(3)) {
                break;
            }
            $charCount = unpack('v', $readRaw(2))[1];
            $flags = ord($readRaw(1));
            $isUtf16 = ($flags & 0x01) !== 0;
            $hasExt = ($flags & 0x04) !== 0;
            $hasRich = ($flags & 0x08) !== 0;

            $richRuns = $hasRich && $ensureBytes(2) ? unpack('v', $readRaw(2))[1] : 0;
            $extSize = $hasExt && $ensureBytes(4) ? unpack('V', $readRaw(4))[1] : 0;

            $strBuf = '';
            $charsLeft = $charCount;
            while ($charsLeft > 0 && $cIdx < $chunkCount) {
                if ($cPos >= strlen($chunks[$cIdx])) {
                    $cIdx++;
                    $cPos = 0;
                    if ($cIdx >= $chunkCount || $cPos >= strlen($chunks[$cIdx])) {
                        break;
                    }
                    // First byte of CONTINUE record when a string is split is the new encoding flag
                    $contFlag = ord($chunks[$cIdx][$cPos]);
                    $cPos++;
                    $isUtf16 = ($contFlag & 0x01) !== 0;
                }
                $bytesPerChar = $isUtf16 ? 2 : 1;
                $availChars = intdiv(strlen($chunks[$cIdx]) - $cPos, $bytesPerChar);
                if ($availChars <= 0) {
                    $cIdx++;
                    $cPos = 0;
                    continue;
                }
                $takeChars = min($charsLeft, $availChars);
                $slice = substr($chunks[$cIdx], $cPos, $takeChars * $bytesPerChar);
                $cPos += $takeChars * $bytesPerChar;
                $charsLeft -= $takeChars;
                $strBuf .= self::convertEncoding($slice, $isUtf16 ? 'UTF-16LE' : $codepage);
            }

            if ($richRuns > 0) {
                $skipRaw($richRuns * 4);
            }
            if ($extSize > 0) {
                $skipRaw($extSize);
            }

            $strings[] = $strBuf;
        }

        return $strings;
    }

    private static function decodeBiffShortOrLongString(string $buf, bool $isBiff8, string $codepage): string
    {
        if (strlen($buf) < 2) {
            return '';
        }
        $charCount = unpack('v', substr($buf, 0, 2))[1];
        if ($charCount === 0) {
            return '';
        }
        if ($isBiff8 && strlen($buf) >= 3) {
            $flags = ord($buf[2]);
            $isUtf16 = ($flags & 0x01) !== 0;
            $hasExt = ($flags & 0x04) !== 0;
            $hasRich = ($flags & 0x08) !== 0;
            $offset = 3 + ($hasRich ? 2 : 0) + ($hasExt ? 4 : 0);
            $byteLen = $isUtf16 ? ($charCount * 2) : $charCount;
            $slice = substr($buf, $offset, $byteLen);
            return self::convertEncoding($slice, $isUtf16 ? 'UTF-16LE' : $codepage);
        }
        return self::convertEncoding(substr($buf, 2, $charCount), $codepage);
    }

    private static function decodeRk(int $rk): float
    {
        $isDiv100 = ($rk & 0x01) !== 0;
        $isInt = ($rk & 0x02) !== 0;
        if ($isInt) {
            // Signed 30-bit integer (arithmetic shift right by 2)
            $signed = $rk & 0xFFFFFFFC;
            if ($signed & 0x80000000) {
                $signed -= 0x100000000;
            }
            $val = (float)($signed / 4);
        } else {
            $ieeeHigh = pack('V', $rk & 0xFFFFFFFC);
            $val = unpack('d', "\x00\x00\x00\x00" . $ieeeHigh)[1];
        }
        return $isDiv100 ? ($val / 100.0) : $val;
    }

    private static function formatBiffNumber(float $num): string
    {
        if (!is_finite($num)) {
            return '';
        }
        if (abs($num - round($num)) < 1e-9 && abs($num) < 1e14) {
            return (string)(int)round($num);
        }
        $formatted = rtrim(rtrim(sprintf('%.6F', $num), '0'), '.');
        return $formatted === '-0' ? '0' : $formatted;
    }

    private static function codepageToCharset(int $cp): string
    {
        $map = [
            437   => 'CP437',
            850   => 'CP850',
            1200  => 'UTF-16LE',
            1250  => 'Windows-1250',
            1251  => 'Windows-1251',
            1252  => 'Windows-1252',
            1253  => 'Windows-1253',
            1254  => 'Windows-1254',
            1255  => 'Windows-1255',
            1256  => 'Windows-1256',
            10000 => 'MacRoman',
            28591 => 'ISO-8859-1',
            65001 => 'UTF-8',
        ];
        return $map[$cp] ?? 'Windows-1252';
    }

    /**
     * Reads Excel 2003 SpreadsheetML XML (.xls).
     */
    private static function readSpreadsheetMlXml(string $xmlRaw, int $sheetIndex): array
    {
        $xml = mdash_safe_load_xml($xmlRaw);
        if ($xml === null) {
            throw new \InvalidArgumentException('Unable to parse XML spreadsheet safely.');
        }

        $nsList = $xml->getNamespaces(true);
        $ssNs = $nsList['ss'] ?? 'urn:schemas-microsoft-com:office:spreadsheet';
        $worksheets = [];
        foreach ($xml->Worksheet as $ws) {
            $worksheets[] = $ws;
        }
        if (empty($worksheets)) {
            $worksheets = $xml->xpath('//*[local-name()="Worksheet"]') ?: [];
        }
        if (empty($worksheets)) {
            throw new \InvalidArgumentException('No worksheets found inside XML spreadsheet.');
        }

        $sheets = [];
        foreach ($worksheets as $i => $ws) {
            $attrs = $ws->attributes($ssNs);
            $name = trim((string)($attrs['Name'] ?? $ws['Name'] ?? ('Sheet' . ($i + 1))));
            $sheets[] = ['index' => $i, 'name' => $name];
        }

        $selectedSheet = ($sheetIndex >= 0 && isset($worksheets[$sheetIndex])) ? $sheetIndex : 0;
        $ws = $worksheets[$selectedSheet];
        $rows = [];
        $table = $ws->Table ?? null;
        if ($table !== null) {
            foreach ($table->Row as $rowEl) {
                $rowMap = [];
                $colIdx = 0;
                foreach ($rowEl->Cell as $cellEl) {
                    $cAttrs = $cellEl->attributes($ssNs);
                    $explicitIdx = (int)($cAttrs['Index'] ?? 0);
                    if ($explicitIdx > 0) {
                        $colIdx = $explicitIdx - 1;
                    }
                    $val = isset($cellEl->Data) ? (string)$cellEl->Data : (string)$cellEl;
                    $rowMap[$colIdx] = self::cleanCellString($val);
                    $mergeAcross = (int)($cAttrs['MergeAcross'] ?? 0);
                    $colIdx += 1 + max(0, $mergeAcross);
                }
                if (self::rowHasContent($rowMap)) {
                    $rows[] = self::denseRow($rowMap);
                }
            }
        }

        return [
            'format'         => 'xls-xml',
            'sheets'         => $sheets,
            'selected_sheet' => $selectedSheet,
            'rows'           => $rows,
        ];
    }

    /**
     * Reads HTML-table spreadsheets exported with .xls extension.
     */
    private static function readHtmlTable(string $htmlRaw): array
    {
        if (preg_match('/<!(?:ENTITY|DOCTYPE\s+[^\s>]+\s+\[)/i', $htmlRaw)) {
            throw new \InvalidArgumentException('Unsafe XML/HTML declarations detected in uploaded file.');
        }

        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        try {
            $loaded = @$dom->loadHTML('<?xml encoding="UTF-8">' . $htmlRaw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($prev);
        }

        if (!$loaded) {
            throw new \InvalidArgumentException('Unable to parse HTML-formatted .xls spreadsheet.');
        }

        $tables = $dom->getElementsByTagName('table');
        $bestRows = [];
        foreach ($tables as $table) {
            $candidateRows = [];
            foreach ($table->getElementsByTagName('tr') as $tr) {
                $rowArr = [];
                foreach ($tr->childNodes as $child) {
                    if (!($child instanceof \DOMElement)) {
                        continue;
                    }
                    $tag = strtolower($child->tagName);
                    if ($tag !== 'td' && $tag !== 'th') {
                        continue;
                    }
                    $txt = self::cleanCellString($child->textContent);
                    $rowArr[] = $txt;
                    $colspan = max(1, (int)$child->getAttribute('colspan'));
                    for ($c = 1; $c < $colspan; $c++) {
                        $rowArr[] = '';
                    }
                }
                if (self::rowHasContent($rowArr)) {
                    $candidateRows[] = $rowArr;
                }
            }
            if (count($candidateRows) > count($bestRows)) {
                $bestRows = $candidateRows;
            }
        }

        return [
            'format'         => 'xls-html',
            'sheets'         => [['index' => 0, 'name' => 'Sheet1']],
            'selected_sheet' => 0,
            'rows'           => $bestRows,
        ];
    }

    /**
     * Reads CSV / TSV / delimited text files with BOM stripping & delimiter auto-detection.
     */
    private static function readCsvText(string $filePath, string $raw): array
    {
        $sample = preg_replace('/^\xEF\xBB\xBF/', '', substr($raw, 0, 8192)) ?? substr($raw, 0, 8192);
        $firstLines = preg_split('/\r\n|\r|\n/', $sample, 10) ?: [];
        $delimiter = ',';
        $bestScore = -1;
        foreach ([',', "\t", ';', '|'] as $cand) {
            $counts = [];
            foreach ($firstLines as $line) {
                if (trim($line) === '') {
                    continue;
                }
                $cols = str_getcsv($line, $cand);
                if (count($cols) > 1) {
                    $counts[] = count($cols);
                }
            }
            if (!empty($counts)) {
                $score = array_sum($counts);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $delimiter = $cand;
                }
            }
        }

        $fh = @fopen($filePath, 'rb');
        if (!$fh) {
            throw new \RuntimeException('Unable to read uploaded spreadsheet.');
        }

        $rows = [];
        $lineNo = 0;
        while (($line = fgetcsv($fh, 0, $delimiter)) !== false) {
            if ($lineNo === 0 && isset($line[0])) {
                $line[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string)$line[0]) ?? (string)$line[0];
            }
            $lineNo++;
            $cleaned = [];
            foreach ($line as $cell) {
                $str = (string)$cell;
                if ($str !== '' && !mb_check_encoding($str, 'UTF-8')) {
                    $str = self::convertEncoding($str, 'Windows-1252');
                }
                $cleaned[] = self::cleanCellString($str);
            }
            if (self::rowHasContent($cleaned)) {
                $rows[] = $cleaned;
            }
            if (count($rows) >= 10000) {
                break;
            }
        }
        fclose($fh);

        // Recover CSV exports that contain unescaped inner double quotes (e.g. 20" or 1/2" inside quoted text)
        if (!empty($rows)) {
            $colFreq = [];
            foreach (array_slice($rows, 0, 50) as $r) {
                $cnt = count($r);
                if ($cnt >= 2) {
                    $colFreq[$cnt] = ($colFreq[$cnt] ?? 0) + 1;
                }
            }
            $expectedCols = count($rows[0]);
            if (!empty($colFreq)) {
                arsort($colFreq);
                $expectedCols = (int)array_key_first($colFreq);
            }

            $mismatches = 0;
            foreach ($rows as $r) {
                if (count($r) !== $expectedCols) {
                    $mismatches++;
                }
            }
            if ($expectedCols >= 2 && ($mismatches > 0 || self::hasUnescapedQuoteArtifacts($raw))) {
                $tolerantRows = self::parseTolerantDelimitedCsv($raw, $delimiter, $expectedCols);
                if (!empty($tolerantRows)) {
                    $tolMismatches = 0;
                    foreach ($tolerantRows as $tr) {
                        if (count($tr) !== $expectedCols) {
                            $tolMismatches++;
                        }
                    }
                    if ($tolMismatches < $mismatches || ($mismatches === 0 && $tolMismatches === 0 && count($tolerantRows) >= count($rows))) {
                        $rows = $tolerantRows;
                    }
                }
            }
        }

        return [
            'format'         => $delimiter === "\t" ? 'tsv' : 'csv',
            'sheets'         => [['index' => 0, 'name' => 'Sheet1']],
            'selected_sheet' => 0,
            'rows'           => $rows,
        ];
    }

    private static function hasUnescapedQuoteArtifacts(string $raw): bool
    {
        return (bool)preg_match('/[0-9A-Za-z\/]"(?!")[A-Za-z0-9\-\s]|(?:^|[^"])"(?!")[^",\r\n]*"(?!")[^",\r\n]/', substr($raw, 0, 131072));
    }

    /**
     * Tolerant CSV parser that keeps unescaped inner quotes (e.g., 20" or "Label")
     * inside quoted fields when standard fgetcsv() splits or misaligns columns.
     */
    private static function parseTolerantDelimitedCsv(string $raw, string $delimiter, int $expectedCols): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw;
        if ($text !== '' && !mb_check_encoding($text, 'UTF-8')) {
            $text = self::convertEncoding($text, 'Windows-1252');
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $len = strlen($text);

        $rows = [];
        $row = [];
        $field = '';
        $inQuotes = false;
        $atFieldStart = true;

        $pushCell = static function (string $s): string {
            return self::cleanCellString($s);
        };

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($inQuotes) {
                if ($ch === '"') {
                    $next = ($i + 1 < $len) ? $text[$i + 1] : '';
                    $afterNext = ($i + 2 < $len) ? $text[$i + 2] : '';

                    if ($next === '') {
                        $inQuotes = false;
                    } elseif ($next === '"') {
                        if ($afterNext === $delimiter || $afterNext === "\n" || $afterNext === '') {
                            // Unescaped trailing quote right before closing quote (e.g. Fits 48"-66"","42.68")
                            $field .= '"';
                            $inQuotes = false;
                            $i++;
                        } else {
                            // Escaped double quote "" inside field
                            $field .= '"';
                            $i++;
                        }
                    } elseif ($next === $delimiter) {
                        $inQuotes = false;
                    } elseif ($next === "\n") {
                        $nextLineCh = ($i + 2 < $len) ? $text[$i + 2] : '';
                        $nextLineCh2 = ($i + 3 < $len) ? $text[$i + 3] : '';
                        if ($nextLineCh === '"' && $nextLineCh2 === $delimiter) {
                            // Multi-line field ended line with inch quote and closed on next line (e.g. Fits 44"-54"\n","42.68")
                            $field .= '"';
                        } elseif ($expectedCols > 1 && (count($row) + 1) < $expectedCols && $nextLineCh !== '"') {
                            $field .= '"';
                        } else {
                            $inQuotes = false;
                        }
                    } else {
                        // Unescaped inner quote followed by regular text (e.g. 20" Coca Cola or "TUB TIME TUNES")
                        $field .= '"';
                    }
                } else {
                    $field .= $ch;
                }
            } else {
                if ($ch === '"' && $atFieldStart) {
                    $inQuotes = true;
                    $atFieldStart = false;
                } elseif ($ch === $delimiter) {
                    $row[] = $pushCell($field);
                    $field = '';
                    $atFieldStart = true;
                } elseif ($ch === "\n") {
                    $row[] = $pushCell($field);
                    $field = '';
                    $atFieldStart = true;
                    if (self::rowHasContent($row)) {
                        $rows[] = $row;
                        if (count($rows) >= 10000) {
                            $row = [];
                            break;
                        }
                    }
                    $row = [];
                } else {
                    $field .= $ch;
                    $atFieldStart = false;
                }
            }
        }

        if ($field !== '' || !empty($row)) {
            $row[] = $pushCell($field);
            if (self::rowHasContent($row)) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    private static function colLettersToIndex(string $cellRef): int
    {
        $letters = preg_replace('/[^A-Z]/', '', strtoupper($cellRef));
        $idx = 0;
        $len = strlen($letters);
        for ($i = 0; $i < $len; $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - ord('A') + 1);
        }
        return max(0, $idx - 1);
    }

    private static function convertEncoding(string $bytes, string $fromCharset): string
    {
        if ($bytes === '') {
            return '';
        }
        if (strcasecmp($fromCharset, 'UTF-8') === 0 && mb_check_encoding($bytes, 'UTF-8')) {
            return $bytes;
        }
        if (function_exists('mb_convert_encoding')) {
            $res = @mb_convert_encoding($bytes, 'UTF-8', $fromCharset);
            if (is_string($res)) {
                return $res;
            }
        }
        if (function_exists('iconv')) {
            $res = @iconv($fromCharset, 'UTF-8//IGNORE', $bytes);
            if (is_string($res)) {
                return $res;
            }
        }
        return $bytes;
    }

    private static function cleanCellString(string $val): string
    {
        $val = str_replace(["\r\n", "\r"], "\n", $val);
        $val = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', ' ', $val) ?? $val;
        $val = preg_replace('/[ \t\n]+/u', ' ', $val) ?? $val;
        return trim($val);
    }

    private static function rowHasContent(array $row): bool
    {
        foreach ($row as $v) {
            if (trim((string)$v) !== '') {
                return true;
            }
        }
        return false;
    }

    private static function denseRow(array $rowMap): array
    {
        if (empty($rowMap)) {
            return [];
        }
        $maxKey = max(array_keys($rowMap));
        $dense = [];
        for ($i = 0; $i <= $maxKey; $i++) {
            $dense[$i] = (string)($rowMap[$i] ?? '');
        }
        return $dense;
    }
}
