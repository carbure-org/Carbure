<?php

/**
 * WoobDialog.php
 *
 * Answers the questions of woob while it runs (#703): a bank that validates a connection by a
 * code (SMS, e-mail, code generator) makes woob write "[code] Code received by SMS: " without
 * an end of line, and wait for the code on its standard input.
 *
 * Only the questions of a bank are given to the user (they start with the name of their field
 * between brackets). A yes/no question of woob itself (configure the bank again after a wrong
 * code...) is answered no, and any other one gets the end of its input, as when nobody can
 * answer: woob then fails with its own error.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use Closure;

final class WoobDialog {

    /** A question of a bank at the end of an output: "[field] text: ", on one or more lines (never the JSON of woob) */
    private const QUESTION = '/(?:^|\n)\[[A-Za-z_]\w*\] ((?:(?!\n\s*[\[{]).)+): $/s';

    /** What woob adds to a question whose answer must not be shown */
    private const HIDDEN = ' (hidden input)';

    /** Longest question given */
    private const MAX_LENGTH = 300;

    /** @var array<int, int> Length of each output already read when the last question was answered: 1 (stdout), 2 (stderr) */
    private array $answered = [1 => 0, 2 => 0];

    /** Nobody answered a question in time, or the user gave up */
    private bool $unanswered = false;

    /**
     * Build the dialog with a woob process.
     *
     * @param resource|null $input      The standard input of woob (null once closed)
     * @param Closure|null  $onQuestion Receives a question (string) and whether its answer must be hidden (bool),
     *                                  returns the answer or null without one; null: no question is
     *                                  answered, the input is closed at once
     */
    public function __construct(private mixed $input, private ?Closure $onQuestion)
    {
        if ($onQuestion === null) {
            $this->close();
        }
    }

    /**
     * Whether woob may still be answered.
     *
     * @return bool
     */
    public function isOpen(): bool
    {
        return $this->input !== null;
    }

    /**
     * Whether a question stayed without an answer.
     *
     * @return bool
     */
    public function isUnanswered(): bool
    {
        return $this->unanswered;
    }

    /**
     * Close the standard input of woob: it reads its end and stops waiting.
     *
     * @return void
     */
    public function close(): void
    {
        if ($this->input !== null) {
            fclose($this->input);
            $this->input = null;
        }
    }

    /**
     * Answer the question woob waits on, if any: called when woob has been silent for a
     * while. The question is then ended by a line feed in the output, woob writing its next
     * line (the data) just after it.
     *
     * @param array<int, string> $output  The outputs read so far: 1 (stdout), 2 (stderr) (updated)
     * @param array<int, string> $pending The incomplete last line of each output (updated)
     * @return bool True if a question was asked
     */
    public function answer(array &$output, array &$pending): bool
    {
        if ($this->input === null || $this->onQuestion === null) {
            return false;
        }
        // A hidden answer is asked on the error output when woob has no keyboard
        foreach ([1, 2] as $index) {
            $question = self::question(substr($output[$index], $this->answered[$index]));
            if ($question === null) {
                continue;
            }
            $this->reply(($this->onQuestion)($question['text'], $question['hidden']));
            $this->endQuestion($index, $output, $pending);
            return true;
        }
        if (preg_match('/\((Y\/n|y\/N)\): $/', $pending[1]) === 1) {
            fwrite($this->input, "n\n");
            $this->endQuestion(1, $output, $pending);
        } elseif (preg_match('/\S: $/', $pending[1]) === 1) {
            $this->close();
        }
        return false;
    }

    /**
     * End the line of a question answered: what woob writes next is on another line.
     *
     * @param int                $index   The output of the question: 1 (stdout), 2 (stderr)
     * @param array<int, string> $output  The outputs read so far (updated)
     * @param array<int, string> $pending The incomplete last line of each output (updated)
     * @return void
     */
    private function endQuestion(int $index, array &$output, array &$pending): void
    {
        $output[$index] .= "\n";
        $pending[$index] = '';
        $this->answered = [1 => strlen($output[1]), 2 => strlen($output[2])];
    }

    /**
     * Give an answer to woob.
     *
     * @param string|null $answer The answer (null: none, woob stops)
     * @return void
     */
    private function reply(?string $answer): void
    {
        if ($answer === null || $this->input === null) {
            $this->unanswered = true;
            $this->close();
            return;
        }
        fwrite($this->input, $answer . "\n");
    }

    /**
     * The question of a bank at the end of an output.
     *
     * @param string $output The output since the last answer
     * @return array{text: string, hidden: bool}|null The question, null if there is none
     */
    private static function question(string $output): ?array
    {
        $output = str_replace("\r", '', preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $output) ?? $output);
        if (preg_match(self::QUESTION, $output, $match) !== 1) {
            return null;
        }
        $text = trim(preg_replace('/\s+/', ' ', $match[1]) ?? $match[1]);
        $hidden = str_ends_with($text, self::HIDDEN);
        $text = $hidden ? substr($text, 0, -strlen(self::HIDDEN)) : $text;
        return ['text' => mb_substr(rtrim($text, ' :'), 0, self::MAX_LENGTH), 'hidden' => $hidden];
    }
}
