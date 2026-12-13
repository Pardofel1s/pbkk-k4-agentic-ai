<?php

namespace App\Services\Llm;

/**
 * Incrementally strips leaked reasoning blocks (`<think>...</think>`) and
 * stray `</think>` tags from streamed LLM text chunks without delaying normal
 * text that does not contain tag prefixes.
 */
class ThinkTagFilter
{
    private const OPEN_TAG = '<think>';

    private const CLOSE_TAG = '</think>';

    private bool $insideThink = false;

    private bool $trimLeading = false;

    private string $buffer = '';

    /**
     * Feed the next streamed fragment and return only safe visible text ready
     * to emit immediately.
     */
    public function push(string $chunk): string
    {
        if ($chunk === '') {
            return '';
        }

        $this->buffer .= $chunk;

        return $this->drain(false);
    }

    /**
     * Flush any trailing safe text when the stream finishes.
     */
    public function flush(): string
    {
        return $this->drain(true);
    }

    private function drain(bool $eof): string
    {
        $output = '';

        while ($this->buffer !== '') {
            if ($this->insideThink) {
                $closePos = strpos($this->buffer, self::CLOSE_TAG);

                if ($closePos !== false) {
                    $this->buffer = substr($this->buffer, $closePos + strlen(self::CLOSE_TAG));
                    $this->insideThink = false;
                    $this->trimLeading = true;

                    continue;
                }

                // Keep only a possible partial `</think>` tail in case the tag spans chunks.
                $this->buffer = $eof ? '' : $this->trailingTagPrefix($this->buffer, [self::CLOSE_TAG]);

                break;
            }

            if ($this->trimLeading) {
                $trimmed = ltrim($this->buffer);

                if ($trimmed === '') {
                    $this->buffer = '';

                    break;
                }

                $this->buffer = $trimmed;
                $this->trimLeading = false;
            }

            $openPos = strpos($this->buffer, self::OPEN_TAG);
            $closePos = strpos($this->buffer, self::CLOSE_TAG);

            if ($openPos !== false && ($closePos === false || $openPos < $closePos)) {
                if ($openPos > 0) {
                    $output .= substr($this->buffer, 0, $openPos);
                }

                $this->buffer = substr($this->buffer, $openPos + strlen(self::OPEN_TAG));
                $this->insideThink = true;

                continue;
            }

            if ($closePos !== false) {
                if ($closePos > 0) {
                    $output .= substr($this->buffer, 0, $closePos);
                }

                $this->buffer = substr($this->buffer, $closePos + strlen(self::CLOSE_TAG));
                $this->trimLeading = $output === '';

                continue;
            }

            if ($eof) {
                $output .= $this->buffer;
                $this->buffer = '';

                break;
            }

            $tail = $this->trailingTagPrefix($this->buffer, [self::OPEN_TAG, self::CLOSE_TAG]);
            $safeLength = strlen($this->buffer) - strlen($tail);

            if ($safeLength > 0) {
                $output .= substr($this->buffer, 0, $safeLength);
                $this->buffer = $tail;
            }

            break;
        }

        return $output;
    }

    /**
     * Return the longest suffix of $text that is a proper prefix of any tag in $tags.
     *
     * @param  list<string>  $tags
     */
    private function trailingTagPrefix(string $text, array $tags): string
    {
        $maxLen = 0;

        foreach ($tags as $tag) {
            $limit = min(strlen($text), strlen($tag) - 1);

            for ($len = $limit; $len > $maxLen; $len--) {
                if (substr($text, -$len) === substr($tag, 0, $len)) {
                    $maxLen = $len;

                    break;
                }
            }
        }

        return $maxLen > 0 ? substr($text, -$maxLen) : '';
    }
}
