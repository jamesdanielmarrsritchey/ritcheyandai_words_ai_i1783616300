<?php
declare(strict_types=1);

function _tokenize_text_v1(string $s): array
{
    // Tokens: words [A-Za-z]+, numbers [0-9]+, punctuation/symbols as single-char tokens,
    // whitespace merged into one token (spaces/tabs/newlines run together).
    //
    // Note: “words” are ASCII letters only, per your spec.
    $len = strlen($s);
    $i = 0;
    $out = [];

    while ($i < $len) {
        $ch = $s[$i];

        // Whitespace (merge runs)
        if ($ch === " " || $ch === "\t" || $ch === "\n" || $ch === "\r" || $ch === "\v" || $ch === "\f") {
            $j = $i + 1;
            while ($j < $len) {
                $c = $s[$j];
                if ($c !== " " && $c !== "\t" && $c !== "\n" && $c !== "\r" && $c !== "\v" && $c !== "\f") break;
                $j++;
            }
            $out[] = substr($s, $i, $j - $i);
            $i = $j;
            continue;
        }

        // ASCII letters (word)
        $o = ord($ch);
        if (($o >= 65 && $o <= 90) || ($o >= 97 && $o <= 122)) {
            $j = $i + 1;
            while ($j < $len) {
                $c = $s[$j];
                $oc = ord($c);
                if (!(($oc >= 65 && $oc <= 90) || ($oc >= 97 && $oc <= 122))) break;
                $j++;
            }
            $out[] = substr($s, $i, $j - $i);
            $i = $j;
            continue;
        }

        // Digits (number)
        if ($o >= 48 && $o <= 57) {
            $j = $i + 1;
            while ($j < $len) {
                $c = $s[$j];
                $oc = ord($c);
                if (!($oc >= 48 && $oc <= 57)) break;
                $j++;
            }
            $out[] = substr($s, $i, $j - $i);
            $i = $j;
            continue;
        }

        // Everything else => punctuation/symbol as single-char token
        $out[] = $ch;
        $i++;
    }

    return $out;
}

function buildModelTextV1(
    string $inputDirStr,
    string $outputZipStr,
    int $orderNum,
    bool $includeBoundaryStr = true
): void {
    if (!is_dir($inputDirStr)) {
        throw new InvalidArgumentException("Input dir does not exist: " . $inputDirStr);
    }
    $orderNum = max(1, $orderNum);

    $allFilesArr = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($inputDirStr));
    foreach ($it as $fileObj) {
        if ($fileObj->isFile()) {
            $allFilesArr[] = $fileObj->getPathname();
        }
    }

    if (count($allFilesArr) === 0) {
        throw new RuntimeException("No files found under: " . $inputDirStr);
    }

    // Boundary token as an explicit token (single string)
    $boundaryTokenStr = "|"; // internal separator token; not output unless model generates it

    // We'll build a vocab (token->id) while collecting n-gram counts.
    // IDs are uint16-compatible (we'll store token strings in vocab.json).
    $tokenToIdArr = [];
    $vocabArr = []; // id => token

    $orderCountsArr = [];
    for ($kNum = 0; $kNum <= $orderNum; $kNum++) {
        $orderCountsArr[$kNum] = [];
    }

    $orderTotalsArr = [];
    for ($kNum = 0; $kNum <= $orderNum; $kNum++) {
        $orderTotalsArr[$kNum] = [];
    }

    $getTokenId = function (string $tok) use (&$tokenToIdArr, &$vocabArr): int {
        if (isset($tokenToIdArr[$tok])) return $tokenToIdArr[$tok];
        $id = count($vocabArr);
        $tokenToIdArr[$tok] = $id;
        $vocabArr[$id] = $tok;
        return $id;
    };

    foreach ($allFilesArr as $pathStr) {
        $dataStr = file_get_contents($pathStr);
        if ($dataStr === false) continue;

        $tokArr = _tokenize_text_v1($dataStr);
        if (count($tokArr) <= 1) continue;

        if ($includeBoundaryStr) {
            $tokArr[] = $boundaryTokenStr;
        }

        $tokIdArr = [];
        foreach ($tokArr as $tok) {
            $tokIdArr[] = $getTokenId($tok);
        }

        $lenNum = count($tokIdArr);
        if ($lenNum <= 1) continue;

        for ($iNum = 0; $iNum < $lenNum; $iNum++) {
            $nextId = $tokIdArr[$iNum];

            for ($kNum = 0; $kNum <= $orderNum; $kNum++) {
                if ($iNum < $kNum) continue;

                if ($kNum === 0) {
                    $ctxKeyStr = ""; // global context
                } else {
                    // context key: base64 of packed uint16 token IDs
                    $ctxArr = array_slice($tokIdArr, $iNum - $kNum, $kNum);
                    $packedStr = pack("n*", ...$ctxArr); // uint16 big-endian
                    $ctxKeyStr = base64_encode($packedStr);
                    unset($packedStr);
                    unset($ctxArr);
                }

                if (!isset($orderCountsArr[$kNum][$ctxKeyStr])) {
                    $orderCountsArr[$kNum][$ctxKeyStr] = [];
                    $orderTotalsArr[$kNum][$ctxKeyStr] = 0;
                }

                if (!isset($orderCountsArr[$kNum][$ctxKeyStr][$nextId])) {
                    $orderCountsArr[$kNum][$ctxKeyStr][$nextId] = 0;
                }

                $orderCountsArr[$kNum][$ctxKeyStr][$nextId]++;
                $orderTotalsArr[$kNum][$ctxKeyStr]++;
            }
        }
    }

    $zip = new ZipArchive();
    $tmpZipStr = $outputZipStr . ".tmp";
    if ($zip->open($tmpZipStr, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException("Could not create zip: " . $tmpZipStr);
    }

    $orderModelObj = [
        "type" => "text_ngram_v1",
        "orderNum" => $orderNum,
        "includeBoundaryStr" => $includeBoundaryStr,
        "boundaryTokenStr" => $boundaryTokenStr,
        "alphabetTypeStr" => "token_ids_uint16",
        "recordFormatStr" => "varlen_pairs_uint16next_uint32count",
        "noteStr" => "tokenized words/numbers/punctuation; vocab stored as vocab.json; contexts keyed by base64 of packed uint16 token id sequences",
    ];
    $zip->addFromString("meta.json", json_encode($orderModelObj, JSON_UNESCAPED_SLASHES));

    // Store vocab
    // Convert id=>token map into a dense array for stable indexing
    $vocabDenseArr = [];
    $maxId = max(array_keys($vocabArr));
    for ($id = 0; $id <= $maxId; $id++) {
        $vocabDenseArr[$id] = $vocabArr[$id] ?? "";
    }
    $zip->addFromString("vocab.json", json_encode($vocabDenseArr, JSON_UNESCAPED_SLASHES));

    for ($kNum = 0; $kNum <= $orderNum; $kNum++) {
        $idxArr = [];
        $binBytesArr = [];

        foreach ($orderCountsArr[$kNum] as $ctxKeyStr => $nextCountsArr) {
            // compute current offset: sum strlen of already-built pieces
            $offsetNum = 0;
            foreach ($binBytesArr as $chunk) $offsetNum += strlen($chunk);

            $idxArr[$ctxKeyStr] = (string)$offsetNum;

            $pairCountNum = count($nextCountsArr);
            $binBytesArr[] = pack("V", $pairCountNum);

            foreach ($nextCountsArr as $nextId => $countNum) {
                $binBytesArr[] = pack("n", (int)$nextId);      // uint16 token id
                $binBytesArr[] = pack("V", (int)$countNum);     // uint32 count
            }
        }

        $binStr = implode("", $binBytesArr);

        $zip->addFromString("counts_by_order/o" . $kNum . ".bin", $binStr);
        $zip->addFromString(
            "counts_by_order/o" . $kNum . ".idx.json",
            json_encode($idxArr, JSON_UNESCAPED_SLASHES)
        );
    }

    $zip->close();

    if (!rename($tmpZipStr, $outputZipStr)) {
        throw new RuntimeException("Could not finalize model zip: " . $outputZipStr);
    }
}

function buildModelTextV1CliExample(): void
{
    $inputDirStr = __DIR__ . "/train_data";
    $outputZipStr = __DIR__ . "/model_text_v1.zip";
    $orderNum = 8;

    buildModelTextV1(
        $inputDirStr,
        $outputZipStr,
        $orderNum,
        true
    );

    echo "Model built: " . $outputZipStr . PHP_EOL;
}

if (realpath($argv[0] ?? "") === realpath(__FILE__)) {
    buildModelTextV1CliExample();
}
