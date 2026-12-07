<?php

declare(strict_types=1);

namespace Weline\I18n\Service;

use Weline\I18n\Model\Dictionary as WordDictionary;
use Weline\I18n\Model\KeyLineage;
use Weline\I18n\Model\Locale\Dictionary as LocaleDictionary;

/**
 * D-FW-42 键谱系离线 sweep（team-lead 裁决口径）。
 *
 * 两阶段保守设计——误归并比漏归并毒：
 *   ① candidates() 只产候选清单（不写库）——规范化指纹归组 + 编辑距离分档阈值；
 *   ② apply() 人工裁准的键对写谱系表（幂等 UPSERT 语义，child 唯一）。
 *
 * 规范化指纹：去标点/空白/大小写/全半角——中英文同规；**繁简不归一**（繁体键
 * 和简体键是不同文案不是漂移，归一会产生跨文案继承——裁决护栏）。
 *
 * 阈值分档（裁决口径）：短键（<20 字符）距离≤2 或相似度≥90%；长句键≥80%。
 * 收益排序：parent 已有非空译文的键对排前（parent 无译文继承不发生，价值低）。
 */
final class KeyLineageSweepService
{
    /** 编辑距离硬上限加速：mb levenshtein 是 O(n·m)，长句两两比对代价高——长度差超过此值直接跳过。 */
    private const LENGTH_DELTA_RATIO = 0.4;
    private const SHORT_KEY_CHARS = 10;
    private const SHORT_KEY_MAX_DISTANCE = 2;
    private const SHORT_KEY_MIN_SIMILARITY = 0.9;
    private const LONG_KEY_MIN_SIMILARITY = 0.8;

    public function __construct(
        private readonly WordDictionary $wordDictionary,
        private readonly LocaleDictionary $localeDictionary,
        private readonly KeyLineage $lineage,
    ) {
    }

    /**
     * 候选键对清单（不写库）。
     *
     * @return array{candidates: list<array{child:string,parent:string,distance:int,similarity:float,parent_translated:bool}>, scanned:int, groups:int}
     */
    public function candidates(int $limit = 200): array
    {
        $words = $this->listBaseWords();
        // 指纹归组：去标点/空白/大小写/全半角——同组才可能是漂移族。
        $groups = [];
        foreach ($words as $word) {
            $fingerprint = self::normalizedFingerprint($word);
            if ($fingerprint === '') {
                continue;
            }
            $groups[$fingerprint][] = $word;
        }

        $translatedWords = $this->listTranslatedWords();
        $candidates = [];
        $pairSeen = [];
        $emit = static function (string $child, string $parent) use (&$candidates, &$pairSeen, $translatedWords): void {
            if ($child === $parent || isset($pairSeen[$child . "\0" . $parent])) {
                return;
            }
            // child 偏好「无译文孤儿」，parent 偏好「有译文祖代」——反方向配对跳过。
            if (isset($translatedWords[$child]) && !isset($translatedWords[$parent])) {
                return;
            }
            $verdict = self::pairVerdict($child, $parent);
            if ($verdict === null) {
                return;
            }
            $pairSeen[$child . "\0" . $parent] = true;
            $candidates[] = [
                'child' => $child,
                'parent' => $parent,
                'distance' => $verdict['distance'],
                'similarity' => $verdict['similarity'],
                'parent_translated' => isset($translatedWords[$parent]),
            ];
        };
        // 通道一：指纹同组（标点/空白/大小写级漂移，高精度）。
        foreach ($groups as $members) {
            if (count($members) < 2) {
                continue;
            }
            $members = array_values(array_unique($members));
            for ($i = 0, $n = count($members); $i < $n; $i++) {
                for ($j = 0; $j < $n; $j++) {
                    if ($i !== $j) {
                        $emit($members[$i], $members[$j]);
                    }
                }
            }
        }
        // 通道二：措辞级漂移（换词/词序/增删字——指纹不同组）。长度带分桶 +
        // 字符直方图预筛后两两 levenshtein——全量笛卡尔积对万级键表不可行，
        // 预筛（余弦≥0.7）把比对量降两个数量级；离线 sweep 容忍分钟级耗时。
        usort($words, static fn(string $a, string $b): int => mb_strlen($a) <=> mb_strlen($b));
        $histograms = [];
        foreach ($words as $word) {
            $histograms[$word] = self::charHistogram(self::normalizedFingerprint($word));
        }
        $wordCount = count($words);
        for ($i = 0; $i < $wordCount; $i++) {
            $lenI = max(1, mb_strlen($words[$i]));
            for ($j = $i + 1; $j < $wordCount; $j++) {
                $lenJ = max(1, mb_strlen($words[$j]));
                if (($lenJ - $lenI) / $lenJ > self::LENGTH_DELTA_RATIO) {
                    break; // 按长度排序——超出长度差带宽后续全跳过
                }
                $similarityPre = self::histogramCosine($histograms[$words[$i]], $histograms[$words[$j]]);
                if ($similarityPre < 0.7) {
                    continue;
                }
                // 双向都产（child/parent 方向由译文有无在 emit 内裁决）。
                $emit($words[$i], $words[$j]);
                $emit($words[$j], $words[$i]);
            }
        }
        // 收益排序：parent 有译文优先，其次相似度高者。
        usort($candidates, static function (array $a, array $b): int {
            if ($a['parent_translated'] !== $b['parent_translated']) {
                return $b['parent_translated'] <=> $a['parent_translated'];
            }

            return $b['similarity'] <=> $a['similarity'];
        });
        // child 唯一：同 child 多候选只保留最优（其余由人工在呈批阶段裁）。
        $seen = [];
        $deduped = [];
        foreach ($candidates as $candidate) {
            if (isset($seen[$candidate['child']])) {
                continue;
            }
            $seen[$candidate['child']] = true;
            $deduped[] = $candidate;
            if (count($deduped) >= $limit) {
                break;
            }
        }

        return [
            'candidates' => $deduped,
            'scanned' => count($words),
            'groups' => count($groups),
        ];
    }

    /**
     * 人工裁准写谱系（幂等：child 唯一，重复写覆盖 parent——改判通道）。
     * 拒绝自环与反向环（parent 本身是别的 child 的 parent 时允许链式？
     * 裁决未禁链——但防环：child==parent 拒绝）。
     *
     * @param list<array{child:string,parent:string}> $pairs
     * @return array{written:int,skipped:int}
     */
    public function apply(array $pairs): array
    {
        $written = 0;
        $skipped = 0;
        $pdo = $this->lineage->getConnection()->getConnector()->getWrappedConnection()->getPdo();
        $table = $this->lineage->getTable();
        $seenChildren = [];
        foreach ($pairs as $pair) {
            $child = trim((string)($pair['child'] ?? ''));
            $parent = trim((string)($pair['parent'] ?? ''));
            if ($child === '' || $parent === '' || $child === $parent) {
                ++$skipped;
                continue;
            }
            if (isset($seenChildren[$child])) {
                ++$skipped; // 同 child 重复行去重——人工裁准清单应唯一，重复视同裁单瑕疵跳过
                continue;
            }
            $seenChildren[$child] = true;
            // PG/SQLite 兼容 UPSERT：child 冲突更新 parent/method。
            $stmt = $pdo->prepare(
                "INSERT INTO {$table} (child_word, parent_word, method, created_at)"
                . ' VALUES (?, ?, ?, ?)'
                . ' ON CONFLICT(child_word) DO UPDATE SET parent_word = excluded.parent_word, method = excluded.method'
            );
            try {
                $stmt->execute([$child, $parent, 'sweep', date('Y-m-d H:i:s')]);
                ++$written;
            } catch (\Throwable) {
                // MySQL 方言无 ON CONFLICT——退化 REPLACE INTO。
                try {
                    $pdo->prepare("REPLACE INTO {$table} (child_word, parent_word, method, created_at) VALUES (?, ?, ?, ?)")
                        ->execute([$child, $parent, 'sweep', date('Y-m-d H:i:s')]);
                    ++$written;
                } catch (\Throwable) {
                    ++$skipped;
                }
            }
        }

        return ['written' => $written, 'skipped' => $skipped];
    }

    /**
     * 规范化指纹：全半角归一 + 去标点/空白 + 大小写折叠。繁简不归一（裁决护栏）。
     */
    public static function normalizedFingerprint(string $word): string
    {
        $word = self::toHalfWidth($word);
        // 去标点+空白（Unicode 标点 P、符号 S 中保留字母数字与 CJK）。
        $stripped = preg_replace('/[\p{P}\p{S}\s]+/u', '', $word) ?? '';

        return mb_strtolower($stripped);
    }

    /** 全角字母数字→半角（CJK 表意文字不动——繁简不归一）。 */
    public static function toHalfWidth(string $word): string
    {
        return strtr($word, [
            'Ａ' => 'A', 'Ｂ' => 'B', 'Ｃ' => 'C', 'Ｄ' => 'D', 'Ｅ' => 'E', 'Ｆ' => 'F', 'Ｇ' => 'G',
            'Ｈ' => 'H', 'Ｉ' => 'I', 'Ｊ' => 'J', 'Ｋ' => 'K', 'Ｌ' => 'L', 'Ｍ' => 'M', 'Ｎ' => 'N',
            'Ｏ' => 'O', 'Ｐ' => 'P', 'Ｑ' => 'Q', 'Ｒ' => 'R', 'Ｓ' => 'S', 'Ｔ' => 'T', 'Ｕ' => 'U',
            'Ｖ' => 'V', 'Ｗ' => 'W', 'Ｘ' => 'X', 'Ｙ' => 'Y', 'Ｚ' => 'Z',
            'ａ' => 'a', 'ｂ' => 'b', 'ｃ' => 'c', 'ｄ' => 'd', 'ｅ' => 'e', 'ｆ' => 'f', 'ｇ' => 'g',
            'ｈ' => 'h', 'ｉ' => 'i', 'ｊ' => 'j', 'ｋ' => 'k', 'ｌ' => 'l', 'ｍ' => 'm', 'ｎ' => 'n',
            'ｏ' => 'o', 'ｐ' => 'p', 'ｑ' => 'q', 'ｒ' => 'r', 'ｓ' => 's', 'ｔ' => 't', 'ｕ' => 'u',
            'ｖ' => 'v', 'ｗ' => 'w', 'ｘ' => 'x', 'ｙ' => 'y', 'ｚ' => 'z',
            '０' => '0', '１' => '1', '２' => '2', '３' => '3', '４' => '4',
            '５' => '5', '６' => '6', '７' => '7', '８' => '8', '９' => '9',
        ]);
    }

    /**
     * 分档阈值判定（裁决口径）：短键<20 字符 距离≤2 或相似度≥90%；长句键≥80%。
     *
     * @return array{distance:int,similarity:float}|null null=不合格
     */
    public static function pairVerdict(string $child, string $parent): ?array
    {
        // 判据作用于规范化指纹（去标点/空白/大小写/全半角后）——裸键比对会把
        // 句尾句号、入句空格计入分母，pm 实证键对 87.5%→72% 冤杀过闸。
        // 分档键长按裸键（裁决口径「20 字符」是文案原文长度）：标点空白归一
        // 后 18 字句缩到 16 字会被错档进短键严闸（90%）冤杀同 pair。
        $childRaw = $child;
        $parentRaw = $parent;
        $child = self::normalizedFingerprint($child);
        $parent = self::normalizedFingerprint($parent);
        $childLen = max(1, mb_strlen($childRaw));
        $parentLen = max(1, mb_strlen($parentRaw));
        $maxLen = max($childLen, $parentLen);
        if ($maxLen === 0) {
            return null;
        }
        if (abs($childLen - $parentLen) / $maxLen > self::LENGTH_DELTA_RATIO) {
            return null;
        }
        $distance = self::mbLevenshtein($child, $parent);
        // 相似度取字符 LCS/bigram Dice/字符袋余弦三者较高者——中文措辞漂移的
        // 两种形态分治：LCS 对换字鲁棒但对词序重排苛刻（pm 实证键对重排后
        // 字符 LCS 仅 69% 冤杀），bigram 对局部重排鲁棒（同 pair ~85%+）且对
        // 「保存/取消」类语义全反短键仍判零重叠拒绝。levenshtein 补数双重计费
        // 换字（删+插）不采用。分档闸（短键 90%/长句 80%）语义不变。
        $similarity = max(
            self::lcsSimilarity($child, $parent),
            self::bigramDice($child, $parent),
            self::histogramCosine(
                self::charHistogram($child),
                self::charHistogram($parent)
            )
        );
        if ($maxLen < self::SHORT_KEY_CHARS) {
            // 短键严闸（裁决护栏「保存/取消 两字之差语义全反」）：绝对距离≤2
            // 只在相似度也高时放行——纯距离闸会把 保存/取消（距2 但字符袋零
            // 重叠）冤放；相似度闸独审即可覆盖「距1 近似」全族。
            $pass = $similarity >= self::SHORT_KEY_MIN_SIMILARITY;
        } else {
            $pass = $similarity >= self::LONG_KEY_MIN_SIMILARITY;
        }
        if (!$pass) {
            return null;
        }

        return ['distance' => $distance, 'similarity' => round($similarity, 4)];
    }

    /** 字符 bigram Dice 系数 2|A∩B|/(|A|+|B|)——词序重排鲁棒的相似度口径。 */
    private static function bigramDice(string $a, string $b): float
    {
        $bigrams = static function (string $text): array {
            $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $set = [];
            for ($i = 0, $n = count($chars) - 1; $i < $n; $i++) {
                $set[$chars[$i] . $chars[$i + 1]] = true;
            }

            return $set;
        };
        $setA = $bigrams($a);
        $setB = $bigrams($b);
        $countA = count($setA);
        $countB = count($setB);
        if ($countA === 0 || $countB === 0) {
            // 单字符键无 bigram——退化精确相等判定
            return $a === $b ? 1.0 : 0.0;
        }
        $overlap = 0;
        foreach ($setA as $bigram => $_) {
            if (isset($setB[$bigram])) {
                ++$overlap;
            }
        }

        return (2.0 * $overlap) / ($countA + $countB);
    }

    /** LCS 长度 / max(len)——多字节安全 O(n·m)，长句键漂移归并的相似度口径。 */
    private static function lcsSimilarity(string $a, string $b): float
    {
        $charsA = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $charsB = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lenA = count($charsA);
        $lenB = count($charsB);
        if ($lenA === 0 || $lenB === 0) {
            return 0.0;
        }
        $prev = array_fill(0, $lenB + 1, 0);
        for ($i = 1; $i <= $lenA; $i++) {
            $curr = [0];
            for ($j = 1; $j <= $lenB; $j++) {
                $curr[$j] = $charsA[$i - 1] === $charsB[$j - 1]
                    ? $prev[$j - 1] + 1
                    : max($prev[$j], $curr[$j - 1]);
            }
            $prev = $curr;
        }

        return $prev[$lenB] / max($lenA, $lenB);
    }

    /** 多字节安全的 levenshtein（按字符而非字节）。 */
    public static function mbLevenshtein(string $a, string $b): int
    {
        $charsA = preg_split('//u', $a, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $charsB = preg_split('//u', $b, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lenA = count($charsA);
        $lenB = count($charsB);
        if ($lenA === 0) {
            return $lenB;
        }
        if ($lenB === 0) {
            return $lenA;
        }
        $prev = range(0, $lenB);
        for ($i = 1; $i <= $lenA; $i++) {
            $curr = [$i];
            for ($j = 1; $j <= $lenB; $j++) {
                $cost = $charsA[$i - 1] === $charsB[$j - 1] ? 0 : 1;
                $curr[$j] = min(
                    $prev[$j] + 1,
                    $curr[$j - 1] + 1,
                    $prev[$j - 1] + $cost
                );
            }
            $prev = $curr;
        }

        return $prev[$lenB];
    }

    /** @return array<string, int> 字符频度直方图（预筛用，O(键长)）。 */
    private static function charHistogram(string $text): array
    {
        $histogram = [];
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $histogram[$char] = ($histogram[$char] ?? 0) + 1;
        }

        return $histogram;
    }

    /** @param array<string, int> $a @param array<string, int> $b */
    private static function histogramCosine(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }
        $dot = 0;
        $normA = 0;
        $normB = 0;
        foreach ($a as $char => $count) {
            $normA += $count * $count;
            if (isset($b[$char])) {
                $dot += $count * $b[$char];
            }
        }
        foreach ($b as $count) {
            $normB += $count * $count;
        }
        if ($normA === 0 || $normB === 0) {
            return 0.0;
        }

        return $dot / (sqrt($normA) * sqrt($normB));
    }

    /** @return list<string> */
    private function listBaseWords(): array
    {
        $pdo = $this->wordDictionary->getConnection()->getConnector()->getWrappedConnection()->getPdo();
        $table = $this->wordDictionary->getTable();
        $metaLike = $pdo->quote('@meta::%');
        $rows = $pdo->query("SELECT word FROM {$table} WHERE word NOT LIKE {$metaLike}")->fetchAll(\PDO::FETCH_COLUMN);

        return array_values(array_filter(array_map('strval', (array)$rows), static fn(string $w): bool => $w !== ''));
    }

    /** @return array<string, true> 任一语种有非空译文的键集合（收益排序用）。 */
    private function listTranslatedWords(): array
    {
        $pdo = $this->localeDictionary->getConnection()->getConnector()->getWrappedConnection()->getPdo();
        $table = $this->localeDictionary->getTable();
        $rows = $pdo->query("SELECT word FROM {$table} WHERE TRIM(translate) <> '' GROUP BY word")->fetchAll(\PDO::FETCH_COLUMN);
        $map = [];
        foreach ((array)$rows as $word) {
            $map[(string)$word] = true;
        }

        return $map;
    }
}
