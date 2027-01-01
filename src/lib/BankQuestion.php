<?php

/**
 * BankQuestion.php
 *
 * A question of a bank (the code received by SMS...) waiting for the answer of the user who
 * synchronizes (#703). The stream that runs woob opens it and waits; another request, by
 * the same user, answers it. They share a file of the temporary directory, readable only by
 * the server: the code is never in the database, a backup or a log, and the file is deleted
 * as soon as the code is read, or when the stream ends.
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

final class BankQuestion {

    /** Longest code accepted */
    private const MAX_CODE = 100;

    /** An id of question: 128 random bits */
    private const ID = '/^[0-9a-f]{32}$/';

    /**
     * Open a question to a user.
     *
     * @param int $userId The only user who can answer it
     * @return string The id of the question
     */
    public static function open(int $userId): string
    {
        $id = bin2hex(random_bytes(16));
        self::write($id, ['user' => $userId]);
        // The client left: the script stops without coming back to the caller
        register_shutdown_function(self::close(...), $id);
        return $id;
    }

    /**
     * Answer a question.
     *
     * @param string      $id     The id of the question
     * @param int         $userId The user who answers
     * @param string|null $code   The code asked (null: the user gives up)
     * @return void
     * @throws ApiError 400 If the code is empty, too long or has control characters; 404 if the
     *                  question does not wait (any more) for this user
     */
    public static function answer(string $id, int $userId, ?string $code): void
    {
        $code = $code === null ? null : trim($code);
        if ($code !== null && ($code === '' || mb_strlen($code) > self::MAX_CODE || preg_match('/[\x00-\x1f\x7f]/', $code) === 1)) {
            throw new ApiError("The code must contain 1 to " . self::MAX_CODE . " characters", 400, 'bank_code_invalid');
        }
        $question = self::read($id);
        if ($question === null || $question['user'] !== $userId || array_key_exists('code', $question)) {
            throw new ApiError("The bank does not wait for this code any more", 404, 'bank_question_not_found');
        }
        self::write($id, ['user' => $userId, 'code' => $code]);
    }

    /**
     * The answer given to a question.
     *
     * @param string $id The id of the question
     * @return array{code: string|null}|null The code (null: the user gave up), or null while there is no answer
     */
    public static function answerOf(string $id): ?array
    {
        $question = self::read($id);
        return $question !== null && array_key_exists('code', $question) ? ['code' => $question['code']] : null;
    }

    /**
     * Forget a question and its answer.
     *
     * @param string $id The id of the question
     * @return void
     */
    public static function close(string $id): void
    {
        if (is_file(self::file($id))) {
            @unlink(self::file($id));
        }
    }

    /**
     * File of a question.
     *
     * @param string $id The id of the question
     * @return string The path
     */
    private static function file(string $id): string
    {
        return sys_get_temp_dir() . "/carbure-bank-question-$id";
    }

    /**
     * Read a question.
     *
     * @param string $id The id of the question
     * @return array{user: int, code?: string|null}|null The question, null if there is none
     */
    private static function read(string $id): ?array
    {
        if (preg_match(self::ID, $id) !== 1 || !is_file(self::file($id))) {
            return null;
        }
        $question = json_decode((string)@file_get_contents(self::file($id)), true);
        return is_array($question) && is_int($question['user'] ?? null) ? $question : null;
    }

    /**
     * Write a question, whole or not at all: the stream may read it at any time.
     *
     * @param string $id The id of the question
     * @param array{user: int, code?: string|null} $question The question
     * @return void
     * @throws ApiError 500 If the temporary directory cannot be written
     */
    private static function write(string $id, array $question): void
    {
        // Created by tempnam() for the server alone (0600), then renamed
        $file = @tempnam(sys_get_temp_dir(), 'carbure-bank-');
        if ($file === false || file_put_contents($file, json_encode($question, JSON_THROW_ON_ERROR)) === false || !rename($file, self::file($id))) {
            throw new ApiError("The temporary directory cannot be written", 500, 'bank_question_not_saved');
        }
    }
}
