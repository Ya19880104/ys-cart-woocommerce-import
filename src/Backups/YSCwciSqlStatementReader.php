<?php
declare(strict_types=1);

namespace YangSheep\YsCartWooImport\Backups;

defined('ABSPATH') || exit;

use RuntimeException;

/**
 * 把 SQL 備份邊讀邊切成一句一句，不必整份讀進記憶體。
 *
 * 切句規則沿用 0.8.0 的 splitSqlStatements，另外把反引號也當成引號（識別字裡的分號、單引號不會被誤切）：
 * - 單引號、雙引號、反引號裡的分號不切；單、雙引號裡的反斜線跳脫下一個字元。
 * - 引號外的 `--` 到行尾是註解，整段丟掉（檔頭、完成標記、簽章行都是這種註解）。
 * - 其他註解寫法（`#`、斜線星號）這裡不處理，原樣留在語句裡，交給 YSCwciSqlStatementPolicy 整份拒絕。
 *
 * 一句超過上限（預設 64 MB）就丟例外，避免單句吃光記憶體。
 */
final class YSCwciSqlStatementReader
{
    private const NORMAL_STOPS = "'\"`;-";

    private string $buffer = '';
    private ?string $quote = null;
    private bool $escaped = false;
    private bool $lineComment = false;
    private bool $pendingDash = false;
    private int $maxLength;

    public function __construct(int $maxLength = 67108864)
    {
        $this->maxLength = max(1024, $maxLength);
    }

    /**
     * 餵一段內容進來，回傳這段讀完後已經完整的語句（不含結尾分號，已去頭尾空白）。
     *
     * @return array<int, string>
     */
    public function feed(string $chunk): array
    {
        $out = [];
        $length = strlen($chunk);
        $i = 0;

        if ($this->pendingDash && $length > 0) {
            $this->pendingDash = false;
            if ($chunk[0] === '-') {
                $this->lineComment = true;
                $i = 1;
            } else {
                $this->buffer .= '-';
            }
        }

        while ($i < $length) {
            if ($this->lineComment) {
                $newline = strpos($chunk, "\n", $i);
                if ($newline === false) {
                    break;
                }
                $this->lineComment = false;
                $i = $newline + 1;
                continue;
            }

            if ($this->quote !== null) {
                if ($this->escaped) {
                    $this->buffer .= $chunk[$i];
                    $this->escaped = false;
                    ++$i;
                    continue;
                }
                $stops = $this->quote === '`' ? '`' : $this->quote . '\\';
                $run = strcspn($chunk, $stops, $i);
                $this->buffer .= substr($chunk, $i, $run);
                $i += $run;
                if ($i >= $length) {
                    break;
                }
                $char = $chunk[$i];
                $this->buffer .= $char;
                ++$i;
                if ($char === '\\') {
                    $this->escaped = true;
                } else {
                    // 收尾引號；連續兩個引號（'' 或 ``）會在下一圈被當成新的開頭，切句結果一樣。
                    $this->quote = null;
                }
                continue;
            }

            $run = strcspn($chunk, self::NORMAL_STOPS, $i);
            $this->buffer .= substr($chunk, $i, $run);
            $i += $run;
            if ($i >= $length) {
                break;
            }

            $char = $chunk[$i];
            if ($char === '-') {
                if ($i + 1 >= $length) {
                    $this->pendingDash = true;
                    ++$i;
                    break;
                }
                if ($chunk[$i + 1] === '-') {
                    $this->lineComment = true;
                    $i += 2;
                    continue;
                }
                $this->buffer .= '-';
                ++$i;
                continue;
            }

            if ($char === ';') {
                $statement = trim($this->buffer);
                $this->buffer = '';
                if ($statement !== '') {
                    $out[] = $statement;
                }
                ++$i;
                continue;
            }

            $this->buffer .= $char;
            $this->quote = $char;
            ++$i;
        }

        if (strlen($this->buffer) > $this->maxLength) {
            throw new RuntimeException(__('備份檔裡有一句超過大小上限，已拒絕還原。', 'ys-cart-woocommerce-import'));
        }

        return $out;
    }

    /**
     * 檔案讀完：回傳最後一句沒有分號結尾的內容（引號沒關好也照樣回傳，交給白名單拒絕）。
     *
     * @return array<int, string>
     */
    public function finish(): array
    {
        if ($this->pendingDash) {
            $this->pendingDash = false;
            $this->buffer .= '-';
        }

        $tail = trim($this->buffer);
        $this->buffer = '';
        $this->quote = null;
        $this->escaped = false;
        $this->lineComment = false;

        return $tail === '' ? [] : [$tail];
    }
}
