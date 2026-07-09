<?php
declare(strict_types=1);

// _tokenize_text_v1 renamed to fun_b6de854f_tokenize_text_v1 so both can be imported into the same parent script
function fun_b6de854f_tokenize_text_v1(string $s): array
{
    $len = strlen($s);
    $i = 0;
    $out = [];

    while ($i < $len) {
        $ch = $s[$i];

        // whitespace (merge runs)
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

        $o = ord($ch);

        // letters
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

        // digits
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

        // punctuation/symbol single char
        $out[] = $ch;
        $i++;
    }

    return $out;
}

function _readDistributionFromBinAtOffset(string $binStr, int $offsetNum): array
{
    // Record format:
    // - uint32: number of pairs
    // - then (nextId uint16, count uint32) repeated
    if ($offsetNum < 0) return [];

    $binLenNum = strlen($binStr);
    if ($offsetNum + 4 > $binLenNum) return [];

    $pairCountNum = unpack("V", substr($binStr, $offsetNum, 4))[1];
    $posNum = $offsetNum + 4;

    $distArr = [];

    for ($iNum = 0; $iNum < $pairCountNum; $iNum++) {
        if ($posNum + 2 + 4 > $binLenNum) break;

        $nextIdNum = unpack("n", substr($binStr, $posNum, 2))[1];
        $posNum += 2;

        $countNum = unpack("V", substr($binStr, $posNum, 4))[1];
        $posNum += 4;

        $distArr[(int)$nextIdNum] = (int)$countNum;
    }

    return $distArr;
}

function runModelTextV1(
    string $modelZipStr,
    string $promptStr,
    int $genTokenLenNum = 200,
    float $temperatureNum = 1.0,
    int $topKNum = 0,
    float $topPNum = 1.0,
    int $backoffMixMaxOrderNum = 0,
    int $maxBackoffDepthNum = 32,
    bool $repeatPenaltyEnabledBool = false,
    float $repeatPenaltyNum = 1.1,
    int $repeatWindowNum = 32,
    string $whitelistModeStr = "raw", // "raw" or "no_boundary" or "vocab_filter_wordnum_punct"
    array $allowedTokensArr = [] // list of token strings, only used in custom mode
): string {
    if (!file_exists($modelZipStr)) {
        throw new InvalidArgumentException("Model zip not found: " . $modelZipStr);
    }

    $zip = new ZipArchive();
    if ($zip->open($modelZipStr) !== true) {
        throw new RuntimeException("Could not open model zip: " . $modelZipStr);
    }

    $metaStr = $zip->getFromName("meta.json");
    $vocabStr = $zip->getFromName("vocab.json");
    if ($metaStr === false || $vocabStr === false) {
        $zip->close();
        throw new RuntimeException("Missing meta.json or vocab.json in model zip");
    }

    $metaArr = json_decode($metaStr, true);
    if (!is_array($metaArr)) {
        $zip->close();
        throw new RuntimeException("Could not parse meta.json");
    }

    $orderNum = (int)($metaArr["orderNum"] ?? 8);
    $boundaryTokenStr = (string)($metaArr["boundaryTokenStr"] ?? "|");

    $vocabArr = json_decode($vocabStr, true);
    if (!is_array($vocabArr)) {
        $zip->close();
        throw new RuntimeException("Could not parse vocab.json");
    }

    // build token->id for prompt tokens
    $tokToId = [];
    foreach ($vocabArr as $id => $tok) {
        $tokToId[(string)$tok] = (int)$id;
    }

    $zip->close();

    $promptTokArr = fun_b6de854f_tokenize_text_v1($promptStr);
    $stateIdArr = [];
    foreach ($promptTokArr as $tok) {
        if (isset($tokToId[$tok])) $stateIdArr[] = $tokToId[$tok];
        else {
            // Unknown token: skip it for state; generation still works.
            // Alternatively, you'd add UNK to vocab at training time.
        }
    }

    // If prompt had no known tokens, start with empty context.
    $outStr = $promptStr;

    $zip = new ZipArchive();
    if ($zip->open($modelZipStr) !== true) {
        throw new RuntimeException("Could not reopen model zip");
    }

    // Repeat tracking for repeat penalty (token ids)
    $recentIdsArr = [];
    $recentIdsSetArr = [];

    // Prepare whitelist filtering by token id
    $whitelistModeStr = strtolower(trim($whitelistModeStr));
    $allowedSetArr = null;

    if ($whitelistModeStr === "raw") {
        $allowedSetArr = null;
    } elseif ($whitelistModeStr === "no_boundary") {
        $allowedSetArr = [];
        for ($id = 0; $id < count($vocabArr); $id++) {
            if (($vocabArr[$id] ?? "") !== $boundaryTokenStr) $allowedSetArr[$id] = true;
        }
    } elseif ($whitelistModeStr === "custom") {
        $allowedSetArr = [];
        foreach ($allowedTokensArr as $tok) {
            $tok = (string)$tok;
            if (isset($tokToId[$tok])) $allowedSetArr[$tokToId[$tok]] = true;
        }
    } elseif ($whitelistModeStr === "vocab_filter_wordnum_punct") {
        // Keep all vocab tokens by default; but drop whitespace-only tokens at your request if desired.
        // Here we keep everything that tokenizer would produce: words/numbers/whitespace/punct are already in vocab.
        // So this mode is equivalent to raw, but left as a hook.
        $allowedSetArr = null;
    } else {
        throw new InvalidArgumentException("Unknown whitelistModeStr: " . $whitelistModeStr);
    }

    $genTokenLenNum = max(1, $genTokenLenNum);
    $temperatureNum = max(0.00001, $temperatureNum);

    for ($stepNum = 0; $stepNum < $genTokenLenNum; $stepNum++) {
        $stateLenNum = count($stateIdArr);
        $maxKNum = min($orderNum, $stateLenNum);

        $bestAvailKArr = [];
        $mixWeightsArr = [];

        $pickedAnyBool = false;
        $startKNum = $maxKNum;

        $depthCheckedNum = 0;
        for ($kNum = $startKNum; $kNum >= 0; $kNum--) {
            if ($depthCheckedNum >= $maxBackoffDepthNum) break;
            $depthCheckedNum++;

            if ($kNum > 0) {
                if ($stateLenNum < $kNum) continue;
                $ctxArr = array_slice($stateIdArr, $stateLenNum - $kNum, $kNum);
                $packedStr = pack("n*", ...$ctxArr);
                $ctxKeyStr = base64_encode($packedStr);
                unset($packedStr);
                unset($ctxArr);
            } else {
                $ctxKeyStr = "";
            }

            $idxNameStr = "counts_by_order/o" . $kNum . ".idx.json";
            $idxStr = $zip->getFromName($idxNameStr);
            if ($idxStr === false) continue;

            $idxArr = json_decode($idxStr, true);
            if (!is_array($idxArr)) continue;

            if (isset($idxArr[$ctxKeyStr]) === true) {
                $offsetStr = (string)$idxArr[$ctxKeyStr];
                $bestAvailKArr[] = [$kNum, $offsetStr, $ctxKeyStr];
                $mixWeightsArr[] = pow(0.5, (float)($startKNum - $kNum));
                $pickedAnyBool = true;
            }

            unset($idxArr);
            unset($idxStr);

            if ($pickedAnyBool === true && $kNum === $startKNum) {
                if ($backoffMixMaxOrderNum !== 0) {
                    if (($startKNum - $kNum) >= $backoffMixMaxOrderNum) break;
                }
            }
        }

        if ($pickedAnyBool === false) {
            $ctxKeyStr = "";
            $kNum = 0;

            $idxStr = $zip->getFromName("counts_by_order/o0.idx.json");
            if ($idxStr === false) throw new RuntimeException("Missing order-0 index in model");

            $idxArr = json_decode($idxStr, true);
            if (!is_array($idxArr) || !isset($idxArr[$ctxKeyStr])) {
                throw new RuntimeException("Order-0 context missing");
            }

            $offsetStr = (string)$idxArr[$ctxKeyStr];

            $binStr = $zip->getFromName("counts_by_order/o0.bin");
            if ($binStr === false) throw new RuntimeException("Missing order-0 bin in model");

            $distArr = _readDistributionFromBinAtOffset($binStr, (int)$offsetStr);
        } else {
            $distArr = [];
            $distTotalWeightNum = 0.0;

            for ($iNum = 0; $iNum < count($bestAvailKArr); $iNum++) {
                $kUseNum = (int)$bestAvailKArr[$iNum][0];
                $offsetUseStr = (string)$bestAvailKArr[$iNum][1];
                $weightNum = (float)$mixWeightsArr[$iNum];
                $offsetUseNum = (int)$offsetUseStr;

                $binStr = $zip->getFromName("counts_by_order/o" . $kUseNum . ".bin");
                if ($binStr === false) continue;

                $subDistArr = _readDistributionFromBinAtOffset($binStr, $offsetUseNum);

                foreach ($subDistArr as $nextId => $countNum) {
                    if (!isset($distArr[$nextId])) $distArr[$nextId] = 0.0;
                    $distArr[$nextId] += (float)$countNum * $weightNum;
                }

                $distTotalWeightNum += $weightNum;
            }
        }

        // Repeat penalty
        if ($repeatPenaltyEnabledBool === true && count($recentIdsArr) > 0) {
            $penaltyFactorNum = max(1.0, $repeatPenaltyNum);
            foreach ($recentIdsSetArr as $idKeyStr => $_) {
                $id = (int)$idKeyStr;
                if (isset($distArr[$id]) === true) {
                    $distArr[$id] = $distArr[$id] / $penaltyFactorNum;
                }
            }
        }

        // Whitelist filtering
        if ($allowedSetArr !== null) {
            foreach ($distArr as $id => $_) {
                if (!isset($allowedSetArr[(int)$id])) unset($distArr[$id]);
            }
        }

        if (count($distArr) === 0) {
            // fallback to boundary-avoiding if possible
            $fallbackId = null;
            if ($allowedSetArr !== null) {
                $keys = array_keys($allowedSetArr);
                if (count($keys) > 0) $fallbackId = (int)$keys[mt_rand(0, count($keys) - 1)];
            }
            if ($fallbackId === null) $fallbackId = (isset($tokToId[$boundaryTokenStr]) ? $tokToId[$boundaryTokenStr] : 0);
            $chosenId = $fallbackId;
        } else {
            // temperature + count^(1/temp)
            $weightsArr = [];
            $sumWeightNum = 0.0;

            foreach ($distArr as $id => $countNum) {
                $countFloat = max(0.0, (float)$countNum);
                $w = pow($countFloat, 1.0 / $temperatureNum);
                if (!is_finite($w) || $w <= 0.0) continue;
                $weightsArr[(int)$id] = $w;
                $sumWeightNum += $w;
            }

            // topK
            if ($topKNum > 0 && count($weightsArr) > $topKNum) {
                arsort($weightsArr, SORT_NUMERIC);
                $weightsArr = array_slice($weightsArr, 0, $topKNum, true);
            }

            // topP
            if ($topPNum < 1.0 && $topPNum > 0.0 && count($weightsArr) > 1) {
                arsort($weightsArr, SORT_NUMERIC);
                $totalNum = 0.0;
                foreach ($weightsArr as $w) $totalNum += (float)$w;

                if ($totalNum > 0.0) {
                    $cum = 0.0;
                    $filtered = [];
                    foreach ($weightsArr as $id => $w) {
                        $cum += ((float)$w) / $totalNum;
                        $filtered[$id] = $w;
                        if ($cum >= $topPNum) break;
                    }
                    $weightsArr = $filtered;
                }
            }

            $sumWeightNum = 0.0;
            foreach ($weightsArr as $w) $sumWeightNum += (float)$w;

            if ($sumWeightNum <= 0.0) {
                $chosenId = 0;
            } else {
                $rNum = (mt_rand() / mt_getrandmax()) * $sumWeightNum;
                $acc = 0.0;
                $chosenId = 0;
                foreach ($weightsArr as $id => $w) {
                    $acc += (float)$w;
                    if ($rNum <= $acc) { $chosenId = (int)$id; break; }
                }
            }
        }

        $chosenTokStr = (string)($vocabArr[$chosenId] ?? "");
        $outStr .= $chosenTokStr;

        $stateIdArr[] = $chosenId;
        if (count($stateIdArr) > $orderNum) {
            $stateIdArr = array_slice($stateIdArr, -$orderNum);
        }

        if ($repeatPenaltyEnabledBool === true) {
            $recentIdsArr[] = $chosenId;
            if (count($recentIdsArr) > $repeatWindowNum) array_shift($recentIdsArr);

            $recentIdsSetArr = [];
            foreach ($recentIdsArr as $id) $recentIdsSetArr[(string)(int)$id] = true;
        }
    }

    $zip->close();
    return $outStr;
}

function runModelTextV1CliExample(): void
{
    $modelZipStr = __DIR__ . "/model_text_v1.zip";
    $promptStr = "Once upon a time, ";

    $resultStr = runModelTextV1(
        $modelZipStr,
        $promptStr,
        200,
        1.0,   // temperature
        50,    // topK
        0.95,  // topP
        0,     // backoffMixMaxOrderNum
        32,    // maxBackoffDepthNum
        true,  // repeatPenaltyEnabledBool
        1.2,   // repeatPenaltyNum
        48,    // repeatWindowNum
        "no_boundary", // whitelistModeStr
        []     // allowedTokensArr
    );

    echo $resultStr . PHP_EOL;
}

if (realpath($argv[0] ?? "") === realpath(__FILE__)) {
    runModelTextV1CliExample();
}
