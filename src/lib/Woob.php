<?php

/**
 * Woob.php
 *
 * Woob integration utility class
 *
 * @author     Ludovic Toinel
 * @copyright  2026 Carbure App
 */

namespace Carbure\Lib;

use Closure;
use Error;
use Exception;

final class Woob {

    /**
     * Seconds of silence from woob before sending an SSE heartbeat
     */
    private const HEARTBEAT_INTERVAL = 15;

    /** Seconds of silence after which woob may be waiting for the answer to a question */
    private const QUESTION_SILENCE = 1;

    /** Error of a call whose bank asked a code (SMS...) that nobody gave in time */
    public const CODE_NOT_GIVEN = 'The code asked by the bank was not given';

    /**
     * Options of woob for each level of woob_logging (woob 3.7: -d, -v, -q, warnings by
     * default). Never "--logging <level>": woob expands it to --logging-file and writes
     * its logs to a file named after the level in the working directory.
     */
    private const LOGGING_OPTIONS = [
        'debug' => ' --debug', 'info' => ' --verbose', 'warning' => '', 'error' => ' --quiet', 'critical' => ' --quiet',
    ];

    /** Log line of woob below the warnings ("2026-10-12 20:40:53,390:DEBUG:woob.config:...") */
    private const LOG_LINE = '/^(\S+ \S+:)?(DEBUG|INFO):/';

    /** An error reported by woob on stderr (a "Bug(<backend>): ..." of a module included) */
    private const ERROR_LINE = '/error|exception|traceback|unable|no module|^Bug\(/im';

    /** Name of a woob module */
    public const MODULE_NAME = '/^[a-z0-9_]{1,50}$/';

    /** Name of a woob backend: never starting with "-", which woob would read as an option */
    public const BACKEND_NAME = '/^[a-z0-9_][a-z0-9_-]{0,49}$/';

    /**
     * Value of a setting that cannot be written in the configuration file of woob: on more
     * than one line, or between backquotes (woob runs it as a shell command to get the value)
     */
    private const UNSAFE_SETTING = '/[\x00-\x1f\x7f]|^`(.*`)?$/s';

    /**
     * Setting encrypted by Carbure (#532): the command that prints it, between backquotes.
     * woob runs it to read the value (woob/core/backendscfg.py, DictWithCommands).
     */
    private const ENCRYPTED_SETTING = '/^`[^`]*carbure-secret[^` ]* (v1:[A-Za-z0-9+\/=]+)`$/';

    /**
     * Setting of a woob backend, "key = value" or "key: value" (RawConfigParser of woob),
     * not "_module" and the other names woob keeps for itself: the key with its delimiter,
     * the value, the spaces after it
     */
    private const SETTING_LINE = '/^((?!_)[A-Za-z0-9_]+[ \t]*[=:][ \t]*)(.*?)([ \t]*\r?)$/m';

    /**
     * Variable of the environment of woob holding the path of tools/carbure-secret.php,
     * set by Carbure before each run of woob (protectCredentials())
     */
    public const SECRET_TOOL = 'CARBURE_SECRET_TOOL';

    /**
     * Command written before an encrypted value: the tool is found at run time, in
     * SECRET_TOOL, else as "carbure-secret" on the PATH (woob run by hand in the Docker
     * image). Never the path of the installation, which may move.
     */
    private const SECRET_COMMAND = '"${' . self::SECRET_TOOL . ':-carbure-secret}"';

    /** Error of woob when the command of a setting fails (woob/core/backendscfg.py) */
    private const DECRYPTION_FAILED = 'The call to the external tool failed';

    /** Exit code and command of the setting that failed, in that error of woob (CalledProcessError) */
    private const FAILED_COMMAND = "/Command '(.*)' returned non-zero exit status (\d+)/";

    /** Hint woob adds after an error: not its cause */
    private const DEBUG_HINT = '/^Use --debug option to print backtraces/';

    /**
     * Command that runs woob, after making sure that woob will accept to start: it
     * refuses a configuration file of the banks (logins and passwords) readable by
     * the group or the other users, as a file copied into a NAS shared folder often is.
     * Not on a first run of woob before its repository is trusted: woob would trust the
     * keyring of its repository by itself.
     *
     * @param bool $refresh The command refreshes the repositories itself, once trusted by
     *                      an administrator (WoobRepository::update())
     * @return string The command (woob_path of the configuration)
     * @throws Exception If the file stays readable by other users (ACL of the folder)
     * @throws Error If the woob repository must be trusted first (409)
     */
    public static function path(bool $refresh = false): string
    {
        if (!$refresh) {
            WoobRepository::requireTrustBeforeFirstRun();
        }
        $woob_path = Config::get('woob_path');
        $home = self::home();
        $dir = rtrim((string)$home, '/') . '/.config/woob';
        if ($home && is_dir($dir)) {
            if (self::openToOthers($dir)) {
                @chmod($dir, 0700);
            }
            $backends = "$dir/backends";
            if (is_file($backends) && self::openToOthers($backends)) {
                @chmod($backends, 0600);
                if (self::openToOthers($backends)) {
                    throw new Exception("$backends is readable by other users and its permissions cannot be changed "
                        . "(ACL of a NAS shared folder?): allow only its owner to read it (chmod 600)");
                }
            }
        }
        self::protectCredentials();
        // An unset woob_path gives an empty command, as before
        return (string)$woob_path;
    }

    /**
     * Whether a file or directory can be read or written by its group or by other users,
     * read again from the disk (the stat cache is cleared: a chmod may have just changed it)
     *
     * @param string $path Path of the file or directory
     * @return bool True when a permission is granted beyond the owner
     * @phpstan-impure
     */
    private static function openToOthers(string $path): bool
    {
        clearstatcache(true, $path);
        return (fileperms($path) & 0077) !== 0;
    }

    /**
     * Before woob runs: with a key (Secret), encrypt the credentials still in clear in the
     * file of the banks (first start with a key, bank added by hand) and those encrypted
     * with the previous key. The banks whose credentials cannot be decrypted (no key, or
     * another one) are left out of each run of woob (unreadableBackends()). The commands
     * written with the path of the installation by an older version are written again
     * without it, with or without a key.
     *
     * A key that cannot be used (too short, unreadable file, no sodium extension) is
     * logged and leaves the file as it is: it never stops woob here (removing a bank must
     * stay possible); the runs that need to decrypt a credential fail with the reason.
     *
     * @return void
     */
    private static function protectCredentials(): void
    {
        // Where woob finds the tool that decrypts a credential (SECRET_COMMAND)
        putenv(self::SECRET_TOOL . '=' . Config::get('install_dir') . '/tools/carbure-secret.php');
        try {
            $file = self::backendsFile();
        } catch (Exception $e) {
            return;
        }
        if (!is_file($file)) {
            return;
        }
        $key = self::usableKey();
        self::rewriteBackends($file, fn(string $content): string => self::encryptSettings($content, $key));
    }

    /**
     * Whether the credentials can be encrypted, the reason logged when a key is configured
     * but cannot be used: they would otherwise stay in clear without a word.
     *
     * @return bool True if a key is configured and usable
     */
    private static function usableKey(): bool
    {
        $problem = Secret::problem();
        if ($problem !== null) {
            Logger::error("woob: the bank credentials are not encrypted: " . $problem['message']);
            return false;
        }
        try {
            return Secret::available();
        } catch (Exception $e) {
            Logger::error("woob: the bank credentials are not encrypted: " . $e->getMessage());
            return false;
        }
    }

    /**
     * State of the encryption of the bank credentials, for the administrators.
     *
     * @return array{key: bool, problem: string|null, settings: int, encrypted: int, clear: int, undecryptable: int}
     *         key: a key is configured; problem: why a configured key cannot be used
     *         (Secret::KEY_UNREADABLE, Secret::SODIUM_MISSING), null if none; settings:
     *         credentials and settings of the banks; encrypted: those encrypted by Carbure;
     *         clear: those still in clear; undecryptable: encrypted with a key that is no
     *         longer configured
     * @throws Exception If the key is too short
     */
    public static function credentialsStatus(): array
    {
        $status = ['key' => Secret::available(), 'problem' => Secret::problem()['code'] ?? null,
            'settings' => 0, 'encrypted' => 0, 'clear' => 0, 'undecryptable' => 0];
        try {
            $file = self::backendsFile();
        } catch (Exception $e) {
            return $status;
        }
        foreach (is_file($file) ? self::settingLines((string)@file_get_contents($file)) : [] as $value) {
            $status['settings']++;
            if (!preg_match(self::ENCRYPTED_SETTING, $value, $m)) {
                // A command written by hand (password manager) is neither clear nor ours
                $status['clear'] += (int)!str_starts_with($value, '`');
                continue;
            }
            $status['encrypted']++;
            $status['undecryptable'] += (int)($status['key'] && Secret::decrypt($m[1]) === null);
        }
        return $status;
    }

    /**
     * Banks (woob backends) with a credential encrypted by Carbure that cannot be
     * decrypted: no key configured, or not the key it was encrypted with (key rotated
     * without the previous one, backup restored on another instance). woob runs the
     * command of every setting of every bank it loads and stops on the first one that
     * fails: these banks are left out of its runs, so that the others keep syncing (#561).
     *
     * @return list<string> The names of the backends
     * @throws Exception If the key is too short
     */
    public static function unreadableBackends(): array
    {
        try {
            $file = self::backendsFile();
        } catch (Exception $e) {
            return [];
        }
        $content = is_file($file) ? (string)@file_get_contents($file) : '';
        if (!str_contains($content, 'carbure-secret')) {
            return [];
        }
        $key = Secret::available();
        $unreadable = [];
        foreach (self::sectionContents($content) as $backend => $section) {
            foreach (self::settingLines($section) as $value) {
                if (preg_match(self::ENCRYPTED_SETTING, $value, $m) && (!$key || Secret::decrypt($m[1]) === null)) {
                    $unreadable[] = $backend;
                    break;
                }
            }
        }
        return $unreadable;
    }

    /**
     * Content of each section (backend) of a configuration file of woob.
     *
     * @param string $content The content of the file
     * @return array<string, string> The lines of each section, by name
     */
    private static function sectionContents(string $content): array
    {
        $sections = [];
        $name = null;
        foreach (explode("\n", $content) as $line) {
            if (preg_match('/^\[(.+)\][ \t]*\r?$/', $line, $m)) {
                $name = $m[1];
                $sections[$name] = '';
            } elseif ($name !== null) {
                $sections[$name] .= "$line\n";
            }
        }
        return $sections;
    }

    /**
     * Option of woob leaving out the banks whose credentials cannot be decrypted, and
     * refusal when the bank asked is one of them, with what to do.
     *
     * @param string|null $backend The bank the command is for, null for every bank
     * @return string The option (" -e <names>"), or ''
     * @throws Exception If the credentials of the bank asked cannot be decrypted
     */
    private static function readableOnly(?string $backend = null): string
    {
        $unreadable = self::unreadableBackends();
        if ($backend !== null && in_array($backend, $unreadable, true)) {
            throw new Exception("The credentials of the bank $backend cannot be decrypted: " . Secret::KEY . " is missing "
                . "or is not the key they were encrypted with. Give that key back to Carbure, or connect the bank again");
        }
        if ($unreadable === []) {
            return '';
        }
        Logger::warn("woob: bank(s) left out, their credentials cannot be decrypted: " . implode(', ', $unreadable));
        return ' -e ' . escapeshellarg(implode(',', $unreadable));
    }

    /**
     * Values of the settings of every backend of a file of woob (not "_module" and the
     * other names woob keeps for itself).
     *
     * @param string $content The content of the file
     * @return list<string> The values
     */
    private static function settingLines(string $content): array
    {
        preg_match_all(self::SETTING_LINE, $content, $matches);
        return array_values(array_filter($matches[2], fn(string $value): bool => $value !== ''));
    }

    /**
     * A file of woob with its credentials encrypted with the current key: the values in
     * clear, and those encrypted with the previous key. A value that no key decrypts, or a
     * command written by hand between backquotes, keeps its value. Without a key, only
     * the command of the values already encrypted is written again (encryptedCommand()).
     *
     * @param string $content The content of the file
     * @param bool   $key     A key is configured and usable
     * @return string The content to write
     */
    private static function encryptSettings(string $content, bool $key = true): string
    {
        return (string)preg_replace_callback(self::SETTING_LINE,
            fn(array $m): string => $m[1] . self::protectedValue($m[2], $key) . $m[3], $content);
    }

    /**
     * Value of a setting as written in the file of woob after protectCredentials().
     *
     * @param string $value The value read in the file
     * @param bool   $key   A key is configured and usable
     * @return string The value to write
     */
    private static function protectedValue(string $value, bool $key): string
    {
        if (preg_match(self::ENCRYPTED_SETTING, $value, $encrypted)) {
            $clear = $key && !Secret::isCurrent($encrypted[1]) ? Secret::decrypt($encrypted[1]) : null;
            return $clear === null ? self::encryptedCommand($encrypted[1]) : self::encryptedSetting($clear);
        }
        return !$key || $value === '' || str_starts_with($value, '`') ? $value : self::encryptedSetting($value);
    }

    /**
     * Setting written in the file of woob for an encrypted value: the command that
     * prints it.
     *
     * @param string $value The clear value
     * @return string The command between backquotes
     */
    private static function encryptedSetting(string $value): string
    {
        return self::encryptedCommand(Secret::encrypt($value));
    }

    /**
     * Command between backquotes that prints an encrypted value. Only content generated
     * by Carbure: SECRET_COMMAND and base64.
     *
     * @param string $encrypted The value given by Secret::encrypt()
     * @return string The command between backquotes
     */
    private static function encryptedCommand(string $encrypted): string
    {
        return '`' . self::SECRET_COMMAND . ' ' . $encrypted . '`';
    }

    /**
     * Rewrite the file of the woob backends through a function, locked meanwhile; left
     * untouched when the function changes nothing. A failed write keeps the old file
     * (logged): woob then runs on it as before.
     *
     * @param string                   $file    The configuration file of the woob backends
     * @param callable(string): string $rewrite Gives the new content from the current one
     * @return void
     */
    private static function rewriteBackends(string $file, callable $rewrite): void
    {
        try {
            self::lockedBackends($file, false, function (string $content) use ($file, $rewrite): void {
                $new = $rewrite($content);
                if ($new !== $content) {
                    self::replaceBackends($file, $new);
                    Logger::info("woob: bank credentials encrypted (or their command updated) in the file of the banks");
                }
            });
        } catch (Exception $e) {
            Logger::error("woob: the bank credentials could not be encrypted, the file of the banks is kept as it was: "
                . $e->getMessage());
        }
    }

    /**
     * Run a function on the content of the file of the woob backends, the file locked
     * meanwhile. The file is replaced by a new one at each write (replaceBackends()): a
     * process that was waiting for the lock of the old one opens the file again, so that
     * it never reads nor writes a file already replaced.
     *
     * @param string                 $file   The configuration file of the woob backends
     * @param bool                   $create Create the file (readable by its owner only) if missing
     * @param callable(string): void $run    Called with the current content
     * @return bool False if the file does not exist (and is not created)
     * @throws Exception If the file cannot be opened or locked, or by the function
     */
    private static function lockedBackends(string $file, bool $create, callable $run): bool
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $handle = self::openBackends($file, $create);
            if ($handle === null) {
                return false;
            }
            try {
                if (!flock($handle, LOCK_EX)) {
                    throw new Exception("Unable to lock $file");
                }
                if (!self::isCurrentFile($file, $handle)) {
                    // Replaced while this process was waiting for the lock
                    continue;
                }
                $run((string)stream_get_contents($handle));
                return true;
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
        throw new Exception("Unable to lock $file");
    }

    /**
     * Open the file of the woob backends to lock it.
     *
     * @param string $file   The configuration file of the woob backends
     * @param bool   $create Create it (readable by its owner only) if missing
     * @return resource|null Null if it does not exist and is not created
     * @throws Exception If it cannot be opened
     */
    private static function openBackends(string $file, bool $create): mixed
    {
        if (!$create && !is_file($file)) {
            return null;
        }
        $handle = @fopen($file, $create ? 'c+' : 'r');
        if ($handle === false) {
            throw new Exception("Unable to open $file");
        }
        if ($create) {
            // Readable by its owner only before any credential is written in it
            @chmod($file, 0600);
        }
        return $handle;
    }

    /**
     * Whether an open file is still the one at its path (not replaced since it was opened).
     *
     * @param string   $file   The path
     * @param resource $handle The open file
     * @return bool
     */
    private static function isCurrentFile(string $file, mixed $handle): bool
    {
        clearstatcache(true, $file);
        $current = @stat($file);
        $open = fstat($handle);
        return $current !== false && $open !== false
            && $current['ino'] === $open['ino'] && $current['dev'] === $open['dev'];
    }

    /**
     * Replace the file of the woob backends at once: the new content is written to a
     * temporary file next to it (readable by its owner only), then renamed over it. A
     * full disk or a process stopped in the middle leaves the old file whole, never an
     * empty or cut one (the credentials of every bank are in it). Called with the lock of
     * lockedBackends().
     *
     * @param string $file    The configuration file of the woob backends
     * @param string $content The new content
     * @return void
     * @throws Exception If the new file cannot be written (the old one is kept)
     */
    private static function replaceBackends(string $file, string $content): void
    {
        // A link (a file kept elsewhere) is followed: its target is replaced
        $target = is_link($file) ? (realpath($file) ?: $file) : $file;
        $temporary = dirname($target) . '/.' . basename($target) . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $handle = @fopen($temporary, 'x');
        if ($handle === false) {
            throw new Exception("Unable to write $file");
        }
        @chmod($temporary, 0600);
        $written = @fwrite($handle, $content) === strlen($content) && fflush($handle);
        // On the disk before the rename (some file systems of the NAS refuse it: not required)
        @fsync($handle);
        $written = fclose($handle) && $written;
        if (!$written || !@rename($temporary, $target)) {
            @unlink($temporary);
            throw new Exception("Unable to write $file");
        }
    }

    /**
     * Home directory of woob (its configuration, keyrings and modules): the HOME given in
     * the command (Docker: "env HOME=/data/woob woob"), else the one of PHP.
     *
     * @return string|null The directory, null if unknown
     */
    public static function home(): ?string
    {
        $woob_path = (string)Config::get('woob_path');
        $home = preg_match('/\bHOME=(\S+)/', $woob_path, $m) ? trim($m[1], '"\'') : getenv('HOME');
        return $home ? (string)$home : null;
    }

    /**
     * Whether a woob error asks a two-factor authentication, which woob only starts
     * in interactive mode (a user who waits for it in the portal): woob refused to start
     * it, or a validation in the bank app was not done in time or was cancelled
     * (appValidationFailed()).
     *
     * @param string|null $error The error message
     * @return bool
     */
    public static function needsTwoFactor(?string $error): bool
    {
        return (bool)preg_match('/interactive mode to perform a two-factor authentication/i', (string)$error)
            || self::appValidationFailed($error);
    }

    /**
     * Whether a woob error is a validation in the bank app that woob waited for in vain:
     * not done in time (AppValidationExpired: 10 minutes with creditmutuel) or cancelled,
     * or a code asked by the bank that the user did not give (CODE_NOT_GIVEN).
     * Some modules (creditmutuel) start it even without a terminal, when the bank asks
     * it again despite a validation still valid for woob (#470).
     *
     * @param string|null $error The error message
     * @return bool
     */
    public static function appValidationFailed(?string $error): bool
    {
        return (bool)preg_match('/app validation has (expired|been cancelled)|' . self::CODE_NOT_GIVEN . '/i', (string)$error);
    }

    /**
     * Call Woob to get the list of transactions from a bank.
     * Uses proc_open to send SSE heartbeats while waiting for woob to finish,
     * preventing proxy/client timeouts on long-running commands.
     *
     * In interactive mode, the output of woob is a pseudo-terminal (proc_open "pty"): it may then
     * start a two-factor authentication and wait for its validation in the bank app,
     * and each message it writes (other than the data) is given to $onMessage.
     *
     * When woob_debug is enabled, each line of the error output of woob (its debug logs:
     * requests to the bank, Python traceback...) is given live to $onDebug.
     *
     * @param string        $type        The type of transactions to get (coming or history)
     * @param string        $bankId      The bank account identifier
     * @param bool          $interactive Allow woob to ask a two-factor authentication
     * @param callable|null $onMessage   Receives each message of woob (interactive mode)
     * @param callable|null $onDebug     Receives each line of the debug logs of woob (woob_debug)
     * @param callable|null $onCommand   Receives the system command run (shown in the sync log)
     * @param Closure|null  $onQuestion  Answers the questions of the bank (interactive mode, see WoobDialog)
     * @return list<mixed>|null The transaction data or null if no data
     * @throws Exception If woob fails, or reports an error without returning data
     */
    public static function getBankData(string $type, string $bankId, bool $interactive = false, ?callable $onMessage = null, ?callable $onDebug = null, ?callable $onCommand = null, ?Closure $onQuestion = null): ?array
    {
        $command = self::buildCommand($type, $bankId);
        Logger::debug("Calling woob : $command");
        if ($onCommand !== null) {
            $onCommand($command);
        }

        $stderr = '';
        $stdout = self::executeWithHeartbeat($command, $stderr, true, $interactive ? $onMessage : null,
            Config::value('woob_debug') ? $onDebug : null, $interactive, $onQuestion);
        $data = self::parseOutput($type, $stdout);
        self::failOnEmptyWithError($data, $stderr, "woob returned no data");

        return $data;
    }

    /**
     * List the bank accounts of every configured woob backend, or of one of them.
     *
     * In interactive mode (a stream route: SSE heartbeats while waiting), the output of woob
     * is a pseudo-terminal: it may start a two-factor authentication, as on the first
     * connection to a bank (#299), and each message it writes is given to $onMessage.
     *
     * @param string|null   $backend     Only the accounts of this woob backend (-b), else of every one
     * @param bool          $interactive Allow woob to ask a two-factor authentication
     * @param callable|null $onMessage   Receives each message of woob (interactive mode)
     * @param Closure|null  $onQuestion  Answers the questions of the bank (interactive mode, see WoobDialog)
     * @return list<array<mixed>> The accounts: id ("<account>@<backend>"), label, balance, currency...
     * @throws Exception If woob fails or returns nothing while reporting an error
     */
    public static function listAccounts(?string $backend = null, bool $interactive = false, ?callable $onMessage = null, ?Closure $onQuestion = null): array
    {
        $woob_path = self::path();
        $only = $backend === null ? self::readableOnly() : ' -b ' . escapeshellarg($backend) . self::readableOnly($backend);
        $command = "$woob_path bank list$only -f json" . self::loggingOptions();
        Logger::debug("Calling woob : $command");

        // Plain JSON request: no Server-Sent Events heartbeat in the output, unless streamed
        $stderr = '';
        $stdout = self::executeWithHeartbeat($command, $stderr, $interactive, $interactive ? $onMessage : null, null, $interactive, $onQuestion);
        $accounts = self::parseOutput('accounts', $stdout);
        self::failOnEmptyWithError($accounts, $stderr, "woob returned no account");

        return array_values(array_filter($accounts ?? [], fn($a) => is_array($a) && !empty($a['id'])));
    }

    /**
     * First step of a synchronization (#43): list the accounts of the backend of an account
     * and check that the bank gives this one. Some modules (creditmutuel) answer "Account not
     * found" to a history asked before any list.
     *
     * Like getBankData: SSE heartbeats while waiting, and in interactive mode a pseudo-terminal
     * (a two-factor authentication may be asked by this first call).
     *
     * @param string        $bankId      The bank account identifier (<account>@<backend>)
     * @param bool          $interactive Allow woob to ask a two-factor authentication
     * @param callable|null $onMessage   Receives each message of woob (interactive mode)
     * @param callable|null $onDebug     Receives each line of the debug logs of woob (woob_debug)
     * @param callable|null $onCommand   Receives the system command run (shown in the sync log)
     * @param Closure|null  $onQuestion  Answers the questions of the bank (interactive mode, see WoobDialog)
     * @return array<mixed> The account as listed by woob: id, balance, currency (when the bank
     *               gives them)
     * @throws Exception If woob fails, or the account is not in the list
     */
    public static function findAccount(string $bankId, bool $interactive = false, ?callable $onMessage = null, ?callable $onDebug = null, ?callable $onCommand = null, ?Closure $onQuestion = null): array
    {
        $backend = substr((string)strrchr($bankId, '@'), 1);
        if (str_starts_with($bankId, '-') || !preg_match(self::BACKEND_NAME, $backend)) {
            throw new Exception("Invalid bank account $bankId");
        }
        // Their id, and the balance kept for the home page of the portal (#652)
        $command = self::path() . " bank list -b " . escapeshellarg($backend) . self::readableOnly($backend) . " -f json -s id,balance,currency"
            . self::loggingOptions();
        Logger::debug("Calling woob : $command");
        if ($onCommand !== null) {
            $onCommand($command);
        }

        $stderr = '';
        $stdout = self::executeWithHeartbeat($command, $stderr, true, $interactive ? $onMessage : null,
            Config::value('woob_debug') ? $onDebug : null, $interactive, $onQuestion);
        $accounts = self::parseOutput('accounts', $stdout) ?? [];
        self::failOnEmptyWithError($accounts, $stderr, "woob returned no account");

        foreach ($accounts as $account) {
            if (is_array($account) && ($account['id'] ?? null) === $bankId) {
                return $account;
            }
        }
        $count = count(array_filter($accounts, fn($a) => is_array($a) && !empty($a['id'])));
        throw new Exception("Account $bankId not in the $count account(s) listed by woob for $backend");
    }

    /**
     * List the bank backends configured in woob (only their name and module:
     * the configuration, which contains the bank login, is never returned).
     *
     * @return list<array{name: mixed, module: mixed}> The backends (names given by woob)
     */
    public static function listBackends(): array
    {
        $woob_path = self::path();
        $stderr = '';
        $stdout = self::executeWithHeartbeat("$woob_path config list CapBank -f json", $stderr, false);

        $backends = [];
        foreach (self::parseOutput('backends', $stdout) ?? [] as $row) {
            if (is_array($row) && !empty($row['Name'])) {
                $backends[] = ['name' => $row['Name'], 'module' => $row['Module'] ?? $row['Name']];
            }
        }
        usort($backends, fn($a, $b) => strcmp($a['name'], $b['name']));

        return $backends;
    }

    /**
     * List the bank modules supported by woob (cached for a day: the list only
     * changes with woob updates).
     *
     * @return list<array{module: mixed, description: mixed}> The modules (names given by woob)
     */
    public static function listBankModules(): array
    {
        $cacheKey = 'carbure_woob_bank_modules';
        if (self::apcuEnabled()) {
            $cached = apcu_fetch($cacheKey, $found);
            if ($found) {
                return $cached;
            }
        }

        $modules = self::fetchBankModules();

        if ($modules && self::apcuEnabled()) {
            apcu_store($cacheKey, $modules, 86400);
        }

        return $modules;
    }

    /**
     * Whether the APCu cache can be used.
     *
     * @return bool
     */
    private static function apcuEnabled(): bool
    {
        return function_exists('apcu_fetch') && ini_get('apc.enabled');
    }

    /**
     * Ask woob for the bank modules it supports, sorted by name.
     *
     * @return list<array{module: mixed, description: mixed}> The modules (names given by woob)
     */
    private static function fetchBankModules(): array
    {
        $woob_path = self::path();
        $stderr = '';
        $stdout = self::executeWithHeartbeat("$woob_path config modules CapBank -f json", $stderr, false);

        $modules = [];
        foreach (self::parseOutput('modules', $stdout) ?? [] as $row) {
            if (is_array($row) && !empty($row['Name'])) {
                $modules[] = ['module' => $row['Name'], 'description' => $row['Description'] ?? ''];
            }
        }
        usort($modules, fn($a, $b) => strcasecmp($a['description'] ?: $a['module'], $b['description'] ?: $b['module']));

        return $modules;
    }

    /**
     * Settings asked by a woob bank module (login, password, website...), to
     * build the form of the portal. Nothing secret is returned.
     *
     * @param string $module The woob module (e.g. bnp)
     * @return array{module: mixed, description: string, fields: list<array{key: string, label: string,
     *               description: string, default: string, required: bool, masked: bool, regexp: string|null,
     *               choices: list<array{value: string, label: string}>}>} The module and its fields
     * @throws Exception If woob does not know the module
     * @throws Error If the module must be installed before the woob repository is trusted (409)
     */
    public static function moduleFields(string $module): array
    {
        $info = self::moduleInfo($module);
        // woob only describes the settings of an installed module: install it first
        if (!isset($info['config'])) {
            self::installModule($module);
            $info = self::moduleInfo($module);
        }

        $fields = [];
        foreach (($info['config'] ?? []) as $key => $field) {
            $choices = [];
            $given = (array)($field['choices'] ?? []);
            // woob gives either {value: label} or a list of values: decided for the whole
            // field, PHP turning numeric keys ({"14707": "Alsace…"}) into ints (#327)
            $values = array_is_list($given);
            foreach ($given as $value => $label) {
                $choices[] = $values && !is_array($label)
                    ? ['value' => (string)$label, 'label' => (string)$label]
                    : ['value' => (string)$value, 'label' => (string)$label];
            }
            // Booleans are offered as y/n choices: false must stay "n", not the first choice
            $default = $field['default'] ?? '';
            if (is_bool($default)) {
                $default = $default ? 'y' : 'n';
            }
            $fields[] = [
                'key' => (string)$key,
                'label' => (string)($field['label'] ?? $key),
                'description' => (string)($field['description'] ?? ''),
                'default' => is_scalar($default) ? (string)$default : '',
                'required' => !empty($field['required']),
                'masked' => !empty($field['masked']),
                'regexp' => is_string($field['regexp'] ?? null) ? $field['regexp'] : null,
                'choices' => $choices,
            ];
        }

        return ['module' => $info['name'], 'description' => (string)($info['description'] ?? ''), 'fields' => $fields];
    }

    /**
     * Description of a woob module (with its settings once installed).
     *
     * @param string $module The woob module
     * @return array<mixed> The description given by "woob config info"
     * @throws Exception If woob does not know the module
     */
    private static function moduleInfo(string $module): array
    {
        $woob_path = self::path();
        $stderr = '';
        $stdout = self::executeWithHeartbeat("$woob_path config info " . escapeshellarg($module) . " -f json", $stderr, false);
        foreach (self::parseOutput('module', $stdout) ?? [] as $row) {
            if (is_array($row) && isset($row['name'])) {
                return $row;
            }
        }
        throw new Exception("woob does not know the module $module" . self::lastLine($stderr ?: $stdout));
    }

    /**
     * Install a woob module: "config add" installs it, then stops at the first
     * setting it asks for (no input). A backend created anyway (module without
     * settings) is removed.
     *
     * Not before the keyring of the woob repository is trusted: woob checks the signature
     * of a module with it ("No keyring found" otherwise), and would trust it by itself on
     * a first run.
     *
     * @param string $module The woob module
     * @return void
     * @throws Error If the woob repository is not trusted yet (409), or woob cannot load the module (422)
     */
    private static function installModule(string $module): void
    {
        if (!WoobRepository::isTrusted()) {
            throw new Error(WoobRepository::TRUST_FIRST . ", to install the module $module", 409);
        }
        $woob_path = self::path();
        $probe = 'carbure_install_probe';
        $process = proc_open("$woob_path config add " . escapeshellarg($module) . ' ' . escapeshellarg($probe) . ' < /dev/null',
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return;
        }
        $stdout = (string)stream_get_contents($pipes[1]);
        $stderr = (string)stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        if (stripos($stdout, 'successfully added') !== false) {
            self::configRemove($probe);
        }
        self::checkModuleLoaded($module, "$stdout\n$stderr");
    }

    /**
     * Check that woob could load a module it installed: a module needing a Python package
     * missing from the environment of woob is refused ("Unable to load module ...: Module
     * requires python package ... but not installed"), and woob then describes no setting.
     *
     * @param string $module The woob module
     * @param string $output What woob wrote while installing it
     * @return void
     * @throws Error If woob cannot load the module (422, with the cause given by woob)
     */
    private static function checkModuleLoaded(string $module, string $output): void
    {
        if (preg_match('/Unable to load module[^\r\n]*/', $output, $match)) {
            Logger::warn("woob cannot load the module $module: $match[0]");
            throw new Error("woob cannot load the bank module $module: " . rtrim($match[0], '. ')
                . '. Its Python packages are missing from the environment of woob', 422);
        }
    }

    /**
     * Configure a bank backend in woob with the settings typed in the portal
     * (woob keeps them; Carbure does not store them).
     *
     * The settings hold the bank credentials: they are never given on the command line
     * of woob ("woob config add" only reads them there, where any process of the
     * container sees them in /proc/<pid>/cmdline). The backend is written in the
     * configuration file of woob instead, as "woob config add" does: a section named
     * after the backend, with the module and the settings (RawConfigParser format, the
     * file readable by its owner only). The module is installed before (moduleFields()).
     *
     * @param string $module  The woob module
     * @param string $backend The backend name
     * @param array<string, string> $params The settings: key => value
     * @return void
     * @throws Exception If the backend cannot be written (name taken, invalid setting, file)
     * @throws Error If the woob repository must be trusted first (409)
     */
    public static function addBackend(string $module, string $backend, array $params): void
    {
        // Same checks as before running woob (repository trusted, file readable by its owner only)
        self::path();
        // The settings are not logged: they contain the bank credentials
        try {
            self::appendBackend(self::backendsFile(), self::backendSection($module, $backend, $params));
        } catch (Exception $e) {
            Logger::error("woob could not add the backend $backend ($module)");
            throw new Exception("woob could not add the bank: " . $e->getMessage());
        }
    }

    /**
     * Section of the configuration file of woob for a backend, as written by woob
     * (RawConfigParser: lowercase keys, "key = value" lines, then an empty line).
     *
     * @param string $module  The woob module
     * @param string $backend The backend name
     * @param array<string, string> $params The settings: key => value
     * @return string The section
     * @throws Exception If a name, a key or a value cannot be written on one line of the file
     */
    private static function backendSection(string $module, string $backend, array $params): string
    {
        if (!preg_match(self::MODULE_NAME, $module) || !preg_match(self::BACKEND_NAME, $backend)) {
            throw new Exception("Invalid woob module or backend name");
        }
        $section = "[$backend]\n_module = $module\n";
        foreach ($params as $key => $value) {
            // Read stripped by woob
            $value = trim($value);
            if (!preg_match('/^[A-Za-z0-9_]{1,100}$/', (string)$key) || preg_match(self::UNSAFE_SETTING, $value)) {
                throw new Exception("Invalid setting $key");
            }
            // Encrypted when a key is configured: the file then holds no credential
            $section .= strtolower((string)$key) . " = " . (Secret::available() && $value !== '' ? self::encryptedSetting($value) : $value) . "\n";
        }
        return "$section\n";
    }

    /**
     * Add a section to the configuration file of the woob backends (created readable by
     * its owner only, as woob refuses to start otherwise), locked while it is written.
     *
     * @param string $file    The configuration file of the woob backends
     * @param string $section The section of the backend ("[name]\n...")
     * @return void
     * @throws Exception If the backend already exists or the file cannot be written
     */
    private static function appendBackend(string $file, string $section): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
            throw new Exception("Unable to create $dir");
        }
        self::lockedBackends($file, true, function (string $content) use ($file, $section): void {
            $name = substr($section, 1, (int)strpos($section, ']') - 1);
            if (in_array($name, self::sections($content), true)) {
                throw new Exception("Backend \"$name\" already exists.");
            }
            $separator = $content !== '' && !str_ends_with($content, "\n") ? "\n" : '';
            self::replaceBackends($file, $content . $separator . $section);
        });
    }

    /**
     * Replace the settings of a backend already in the configuration file of woob (its
     * credentials typed again: changed password, key lost), written as addBackend() writes
     * them (encrypted when a key is configured, refused on more than one line or between
     * backquotes). The settings woob keeps for itself (names starting with "_", other than
     * "_module") are kept. The file is replaced at once, locked meanwhile.
     *
     * @param string $module  The woob module of the backend
     * @param string $backend The backend name
     * @param array<string, string> $params The settings: key => value
     * @return string The previous section, to write it back (restoreBackend())
     * @throws Exception If the backend is not in the file, or a setting or the file cannot be written
     * @throws Error If the woob repository must be trusted first (409)
     */
    public static function updateBackend(string $module, string $backend, array $params): string
    {
        // Same checks as before running woob (repository trusted, file readable by its owner only)
        self::path();
        $previous = '';
        // The settings are not logged: they contain the bank credentials
        try {
            $section = self::backendSection($module, $backend, $params);
            $file = self::backendsFile();
            $missing = "Backend \"$backend\" is not in the file of the banks";
            $found = self::lockedBackends($file, false, function (string $content) use ($file, $backend, $section, $missing, &$previous): void {
                $old = self::sectionContents($content)[$backend] ?? null;
                if ($old === null) {
                    throw new Exception($missing);
                }
                $previous = "[$backend]\n$old";
                self::replaceBackends($file, self::withSection($content, $backend, self::withInternalSettings($section, $previous)));
            });
            if (!$found) {
                throw new Exception($missing);
            }
        } catch (Exception $e) {
            Logger::error("woob could not update the backend $backend ($module)");
            throw new Exception("woob could not update the bank: " . $e->getMessage());
        }
        Logger::info("woob: credentials of the bank $backend updated");
        return $previous;
    }

    /**
     * Write back the section of a backend as it was before updateBackend() (the bank refused
     * the new credentials): the credentials that worked are not lost to a typing error.
     *
     * @param string $backend The backend name
     * @param string $section The previous section, as returned by updateBackend()
     * @return void
     */
    public static function restoreBackend(string $backend, string $section): void
    {
        try {
            $file = self::backendsFile();
            self::lockedBackends($file, false, function (string $content) use ($file, $backend, $section): void {
                if (in_array($backend, self::sections($content), true)) {
                    self::replaceBackends($file, self::withSection($content, $backend, $section));
                }
            });
        } catch (Exception $e) {
            Logger::error("woob: the previous credentials of the bank $backend could not be written back: " . $e->getMessage());
        }
    }

    /**
     * A new section of a backend with the settings woob keeps for itself in its previous
     * one (names starting with "_", other than "_module"), after its module.
     *
     * @param string $section  The new section ("[name]\n_module = ...\n...")
     * @param string $previous The previous section
     * @return string
     */
    private static function withInternalSettings(string $section, string $previous): string
    {
        preg_match_all('/^_(?!module\b)[A-Za-z0-9_]+[ \t]*[=:].*$/m', $previous, $matches);
        if ($matches[0] === []) {
            return $section;
        }
        $lines = explode("\n", $section, 3);
        return "$lines[0]\n$lines[1]\n" . implode("\n", array_map('rtrim', $matches[0])) . "\n" . $lines[2];
    }

    /**
     * A configuration file of woob with the section of a backend replaced, at its place.
     *
     * @param string $content The content of the file
     * @param string $backend The backend name
     * @param string $section The new section ("[name]\n...")
     * @return string
     */
    private static function withSection(string $content, string $backend, string $section): string
    {
        $kept = [];
        $inSection = false;
        foreach (explode("\n", $content) as $line) {
            if (preg_match('/^\[(.+)\][ \t]*\r?$/', $line, $m)) {
                $inSection = $m[1] === $backend;
                if ($inSection) {
                    // Ends with an empty line, as woob writes it
                    $kept[] = rtrim($section, "\n") . "\n";
                }
            }
            if (!$inSection) {
                $kept[] = $line;
            }
        }
        $content = implode("\n", $kept);
        return str_ends_with($content, "\n") ? $content : "$content\n";
    }

    /**
     * Names of the sections (backends) of a configuration file of woob.
     *
     * @param string $content The content of the file
     * @return list<string>
     */
    private static function sections(string $content): array
    {
        preg_match_all('/^\[(.+)\][ \t]*\r?$/m', $content, $matches);
        return $matches[1];
    }

    /**
     * Remove the section of a backend from the configuration file of woob, if it is still
     * there (its credentials with it).
     *
     * @param string $file    The configuration file of the woob backends
     * @param string $backend The backend name
     * @return void
     */
    private static function removeSection(string $file, string $backend): void
    {
        try {
            self::lockedBackends($file, false, function (string $content) use ($file, $backend): void {
                if (in_array($backend, self::sections($content), true)) {
                    self::replaceBackends($file, self::withoutSection($content, $backend));
                }
            });
        } catch (Exception $e) {
            Logger::error("woob: the bank $backend could not be removed from the file of the banks: " . $e->getMessage());
        }
    }

    /**
     * A configuration file of woob without the section of a backend: from its header to
     * the next section, or the end of the file.
     *
     * @param string $content The content of the file
     * @param string $backend The backend name
     * @return string
     */
    private static function withoutSection(string $content, string $backend): string
    {
        $kept = [];
        $inSection = false;
        foreach (explode("\n", $content) as $line) {
            if (preg_match('/^\[(.+)\][ \t]*\r?$/', $line, $m)) {
                $inSection = $m[1] === $backend;
            }
            if (!$inSection) {
                $kept[] = $line;
            }
        }
        $content = implode("\n", $kept);
        return $content === '' || str_ends_with($content, "\n") ? $content : "$content\n";
    }

    /**
     * Configuration file of the woob backends (logins and passwords of the banks), found
     * as woob finds it: WOOB_BACKENDS, else "backends" in WOOB_WORKDIR, else in
     * $XDG_CONFIG_HOME/woob, else in $HOME/.config/woob. Each variable is read in the
     * command woob_path ("env HOME=/data/woob woob"), else in the environment of PHP,
     * which woob inherits.
     *
     * @return string The path of the file
     * @throws Exception If the home directory of woob is unknown
     */
    public static function backendsFile(): string
    {
        $file = self::commandEnv('WOOB_BACKENDS');
        if ($file !== null) {
            return $file;
        }
        $workdir = self::commandEnv('WOOB_WORKDIR')
            ?? (($config = self::commandEnv('XDG_CONFIG_HOME')) !== null ? "$config/woob" : null);
        $home = self::home();
        if ($workdir === null && $home === null) {
            throw new Exception("Unknown home directory of woob: set HOME in woob_path");
        }
        return rtrim($workdir ?? "$home/.config/woob", '/') . '/backends';
    }

    /**
     * Value of an environment variable for woob: set in the command woob_path
     * ("env NAME=value woob"), else in the environment of PHP.
     *
     * @param string $name The name of the variable
     * @return string|null The value, null if unset or empty
     */
    private static function commandEnv(string $name): ?string
    {
        $value = preg_match('/(?<![\w-])' . $name . '=(\S+)/', (string)Config::get('woob_path'), $m)
            ? trim($m[1], '"\'') : getenv($name);
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Remove a backend from woob (and the credentials woob kept for it): also from the
     * configuration file of woob when woob did not remove it (a backend written by
     * addBackend() where woob does not read it).
     *
     * @param string $backend The backend name
     * @return void
     */
    public static function removeBackend(string $backend): void
    {
        self::configRemove($backend);
        try {
            self::removeSection(self::backendsFile(), $backend);
        } catch (Exception) {
            // Home directory of woob unknown: nothing written by Carbure
        }
    }

    /**
     * Remove a backend with "woob config remove": a failure (e.g. a backend woob does
     * not know, its credentials then possibly kept) is logged with the output of woob,
     * never thrown (the removal goes on with the file of the backends).
     *
     * @param string $backend The backend name
     * @return void
     */
    private static function configRemove(string $backend): void
    {
        exec(self::path() . ' config remove ' . escapeshellarg($backend) . ' < /dev/null 2>&1', $output, $code);
        if ($code !== 0) {
            Logger::warn("woob config remove $backend failed (exit code: $code)", ['output' => self::loggedOutput(implode("\n", $output))]);
        }
    }

    /**
     * woob may exit with 0 when a backend cannot be loaded or the bank refuses it, with
     * no data or an empty list ("[]") on stdout: nothing + an error on stderr is a
     * failure (e.g. "Bug(bnp): 403 Client Error: Forbidden"), not an empty result.
     *
     * @param array<mixed>|null $data    The data read from stdout
     * @param string            $stderr  The error output of woob
     * @param string            $message The message of the failure, followed by the woob error
     * @return void
     * @throws Exception If there is no data and woob reported an error
     */
    private static function failOnEmptyWithError(?array $data, string $stderr, string $message): void
    {
        if (!$data && preg_match(self::ERROR_LINE, self::withoutLogs($stderr))) {
            Logger::error($message, ["stderr" => self::loggedOutput($stderr)]);
            self::failOnDecryption($stderr);
            throw new Exception($message . self::lastLine($stderr));
        }
    }

    /**
     * Say what happened when woob could not read a credential encrypted by Carbure (its
     * own error only tells that "the call to the external tool failed").
     *
     * @param string $stderr The error output of woob
     * @return void
     * @throws Exception If woob failed on the command of a setting
     */
    private static function failOnDecryption(string $stderr): void
    {
        if (str_contains($stderr, self::DECRYPTION_FAILED)) {
            throw new Exception(self::decryptionError($stderr));
        }
    }

    /**
     * Cause of a failed command of a setting, from the error output of woob (the command
     * writes its own errors there): a command written by hand, the key refused by
     * tools/carbure-secret.php (exit code 2, its reason), the tool or php not found by the
     * shell (126, 127), else the key missing or not the one of the value (1).
     *
     * @param string $stderr The error output of woob
     * @return string The message
     */
    private static function decryptionError(string $stderr): string
    {
        $failed = preg_match(self::FAILED_COMMAND, $stderr, $m) === 1;
        $status = $failed ? (int)$m[2] : 1;
        if ($failed && !str_contains($m[1], 'carbure-secret')) {
            return "A command written between backquotes in the file of the banks failed (exit code $status)";
        }
        if ($status === 2 && preg_match('/^carbure-secret: (.+)$/m', $stderr, $tool)) {
            return "The bank credentials cannot be decrypted: " . trim($tool[1]);
        }
        if ($status === 126 || $status === 127) {
            return "woob could not run the command that decrypts the bank credentials (exit code $status): the php command "
                . "(command line, with the sodium extension) must be on the PATH of woob, and tools/carbure-secret.php "
                . "executable" . self::shellError($stderr);
        }
        if ($status !== 1) {
            return "The command that decrypts the bank credentials failed (exit code $status)";
        }
        return "The bank credentials cannot be decrypted: " . Secret::KEY . " is missing or is not the key "
            . "they were encrypted with. Give that key back to Carbure, or connect the bank again";
    }

    /**
     * Error of the shell or of env when a command cannot be run ("sh: 1: carbure-secret:
     * not found", "env: 'php': No such file or directory").
     *
     * @param string $stderr The error output of woob
     * @return string ": " followed by the line, or ''
     */
    private static function shellError(string $stderr): string
    {
        return preg_match('/^.*(?:not found|No such file or directory|Permission denied).*$/m', $stderr, $m)
            ? ': ' . mb_substr(trim($m[0]), 0, 200) : '';
    }

    /**
     * Last non empty line of an output that is not a debug or info log of woob (the
     * cause of an error comes before woob logs that it stored the session...), nor the
     * hint woob adds after an error, prefixed with ": " (empty string if none).
     *
     * @param string $output The command output
     * @return string The suffix to add to an error message
     */
    private static function lastLine(string $output): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", self::withoutLogs($output))),
            fn(string $line): bool => $line !== '' && !preg_match(self::DEBUG_HINT, $line)));
        return $lines ? ': ' . mb_substr(end($lines), 0, 200) : '';
    }

    /**
     * Error output of woob as written in the logs: complete with woob_debug, otherwise only
     * its last error line (the rest may hold data of the bank: accounts, pages, labels).
     *
     * @param string $stderr The error output of woob
     * @return string
     */
    private static function loggedOutput(string $stderr): string
    {
        return Config::value('woob_debug') ? $stderr : substr(self::lastLine($stderr), 2);
    }

    /**
     * Build the woob CLI command string.
     *
     * @param string $type  The type of transactions to get (coming or history)
     * @param string $bankId The bank account identifier
     * @return string The full command to execute
     * @throws Exception If the account would be read as an option by woob, or the credentials of
     *                   its bank cannot be decrypted
     */
    private static function buildCommand(string $type, string $bankId): string
    {
        $woob_path = self::path();
        $woob_transactions = (int)Config::value('woob_transactions');
        // --auto-update refreshes the repositories after a crash of a module: woob would
        // trust the keyring of its repository by itself if none is trusted yet
        $woob_auto_update = Config::value('woob_auto_update') && WoobRepository::isTrusted();

        $auto_update_flag = $woob_auto_update ? " --auto-update" : "";

        // Never an option of woob ("-x@bank"): refused when the account is followed
        if (str_starts_with($bankId, '-')) {
            throw new Exception("Invalid bank account $bankId");
        }
        // woob loads every bank to read the one of the account: the unreadable ones left out
        $readable = self::readableOnly(str_contains($bankId, '@') ? substr((string)strrchr($bankId, '@'), 1) : null);
        $bankId = escapeshellarg($bankId);

        return "$woob_path bank $type $bankId$readable --count $woob_transactions$auto_update_flag" . self::loggingOptions()
            . " -f json -s date,rdate,amount,raw,label,type,category,card";
    }

    /**
     * Options of woob for its logs: --debug when woob_debug is enabled (it supersedes the
     * level: never "--debug --quiet"), else the level of woob_logging (nothing for an
     * unknown level).
     *
     * @return string The options, with a leading space
     */
    private static function loggingOptions(): string
    {
        if (Config::value('woob_debug')) {
            return self::LOGGING_OPTIONS['debug'];
        }
        return self::LOGGING_OPTIONS[(string)Config::value('woob_logging')] ?? '';
    }

    /**
     * An output of woob without its debug and info log lines (they may mention
     * "error" without being one: a page named error, a retry...).
     *
     * @param string $output The error output of woob
     * @return string
     */
    private static function withoutLogs(string $output): string
    {
        return implode("\n", array_filter(explode("\n", $output), fn(string $line): bool => !preg_match(self::LOG_LINE, $line)));
    }

    /**
     * Give the complete lines of a woob output that are not data (JSON) to a callback,
     * without terminal colors. The incomplete last line stays in the buffer.
     *
     * @param string   $buffer    The output not handled yet (updated)
     * @param callable $onMessage Receives each message
     * @param bool     $data      The output contains data (JSON lines, skipped)
     * @param int      $maxLength Maximum length of a message
     * @return void
     */
    private static function emitMessages(string &$buffer, callable $onMessage, bool $data = true, int $maxLength = 300): void
    {
        while (($end = strpos($buffer, "\n")) !== false) {
            $line = substr($buffer, 0, $end);
            $line = trim(preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $line) ?? $line);
            $buffer = substr($buffer, $end + 1);
            if ($line !== '' && (!$data || ($line[0] !== '[' && $line[0] !== '{'))) {
                $onMessage(mb_substr($line, 0, $maxLength));
            }
        }
    }

    /**
     * Execute a shell command with SSE heartbeats sent during execution.
     *
     * @param string        $command   The shell command to execute
     * @param string        $stderr    Receives the error output of the command
     * @param bool          $heartbeat Send SSE heartbeats while waiting (stream routes only)
     * @param callable|null $onMessage Receives each line of the output that is not data
     * @param callable|null $onError   Receives each line of the error output
     * @param bool          $terminal  Give woob a pseudo-terminal as standard output: woob
     *                                 only starts a two-factor authentication on a terminal
     * @param Closure|null  $onQuestion Answers the questions of the bank (see WoobDialog), none if null
     * @return string The stdout output of the command
     * @throws Exception If the process fails to start or exits with a non-zero code,
     *                   or a question of the bank had no answer
     */
    private static function executeWithHeartbeat(string $command, string &$stderr = '', bool $heartbeat = true, ?callable $onMessage = null, ?callable $onError = null, bool $terminal = false, ?Closure $onQuestion = null): string
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => $terminal ? ['pty'] : ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes);

        if (!is_resource($process)) {
            throw new Exception("Failed to start woob process");
        }

        // Without anyone to answer, the input of woob is closed at once
        $dialog = new WoobDialog($pipes[0], $terminal ? $onQuestion : null);
        $output = self::readOutputs([1 => $pipes[1], 2 => $pipes[2]], $heartbeat, [1 => $onMessage, 2 => $onError], $dialog);
        $dialog->close();

        // The terminal turns each "\n" into "\r\n" (a raw "\r" never appears in JSON)
        $stdout = $terminal ? str_replace("\r\n", "\n", $output[1]) : $output[1];
        $stderr = $output[2];
        $code = proc_close($process);
        if ($dialog->isUnanswered()) {
            throw new Exception(self::CODE_NOT_GIVEN);
        }
        self::checkExitCode($code, $stdout, $stderr);

        return $stdout;
    }

    /**
     * Read stdout and stderr of a process until both are closed, sending a heartbeat
     * each time woob stays silent for HEARTBEAT_INTERVAL seconds, and answering its questions.
     *
     * @param array<int, resource>       $open      The pipes to read: 1 (stdout), 2 (stderr)
     * @param bool                       $heartbeat Send SSE heartbeats while waiting
     * @param array<int, callable|null>  $callbacks Receive the lines of each pipe (or null)
     * @param WoobDialog                 $dialog    Answers the questions of woob
     * @return array<int, string> The output of each pipe: 1 (stdout), 2 (stderr)
     */
    private static function readOutputs(array $open, bool $heartbeat, array $callbacks, WoobDialog $dialog): array
    {
        $output = [1 => '', 2 => ''];
        $pending = [1 => '', 2 => ''];
        $silence = 0;

        while (!empty($open)) {
            $read = array_values($open);
            $write = null;
            $except = null;

            $wait = $dialog->isOpen() ? self::QUESTION_SILENCE : self::HEARTBEAT_INTERVAL;
            if (stream_select($read, $write, $except, $wait) === 0) {
                $silence = $dialog->answer($output, $pending) ? 0 : $silence + $wait;
                if ($heartbeat && $silence >= self::HEARTBEAT_INTERVAL) {
                    Webservice::sendHeartbeat();
                    $silence = 0;
                }
                continue;
            }
            $silence = 0;

            // In the order of the pipes, as given back by stream_select()
            foreach ($open as $index => $pipe) {
                if (in_array($pipe, $read, true)) {
                    self::readChunk($index, $open, $output, $pending, $callbacks[$index]);
                }
            }
        }

        return $output;
    }

    /**
     * Read the next chunk of a pipe (closed at its end) and give its complete lines
     * to the callback of the pipe.
     *
     * @param int                       $index    The pipe: 1 (stdout), 2 (stderr)
     * @param array<int, resource>      $open     The pipes still open (updated)
     * @param array<int, string>        $output   The output read so far (updated)
     * @param array<int, string>        $pending  The output not given to the callback yet (updated)
     * @param callable|null             $callback Receives the lines of the pipe
     * @return void
     */
    private static function readChunk(int $index, array &$open, array &$output, array &$pending, ?callable $callback): void
    {
        $pipe = $open[$index];
        // A pseudo-terminal ends with a read error (EIO) instead of an empty read
        $chunk = @fread($pipe, 8192);
        if ($chunk === '' || $chunk === false) {
            fclose($pipe);
            unset($open[$index]);
            $chunk = "\n";
        } else {
            $output[$index] .= $chunk;
        }
        // stdout: messages besides the data; stderr: logs, kept longer (requests, tracebacks)
        if ($callback !== null) {
            $pending[$index] .= $chunk;
            self::emitMessages($pending[$index], $callback, $index === 1, $index === 1 ? 300 : 2000);
        }
    }

    /**
     * Log the output of woob (woob_debug) and fail on a non-zero exit code.
     *
     * @param int    $return_var The exit code of woob
     * @param string $stdout     The standard output
     * @param string $stderr     The error output
     * @return void
     * @throws Exception If woob exited with a non-zero code
     */
    private static function checkExitCode(int $return_var, string $stdout, string $stderr): void
    {
        if (Config::value('woob_debug')) {
            Logger::debug("Woob stdout", ["stdout" => $stdout]);
            Logger::debug("Woob stderr", ["stderr" => $stderr]);
        }

        if ($return_var != 0) {
            // The whole output (accounts, transactions, pages of the bank) only with woob_debug
            Logger::error("Error while calling woob (exit code: $return_var)", Config::value('woob_debug')
                ? ["stdout" => $stdout, "stderr" => $stderr] : ["stderr" => self::loggedOutput($stderr)]);

            self::failOnDecryption($stderr);

            // The last line of the error output usually gives the cause (e.g. a Python exception)
            throw new Exception("Error while calling woob (exit code: $return_var)" . self::lastLine($stderr));
        }
    }

    /**
     * Parse the JSON output returned by woob.
     *
     * @param string $type   The transaction type (for logging)
     * @param string $stdout The raw stdout from the woob process
     * @return list<mixed>|null The parsed transaction data or null if empty
     */
    private static function parseOutput(string $type, string $stdout): ?array
    {
        $lines = array_filter(explode("\n", trim($stdout)));

        if (count($lines) === 0) {
            Logger::warn("No data received from the bank");
            return null;
        }

        $data = [];
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);
            // Not JSON, or an empty list ("[]": nothing, not one empty row)
            if ($decoded === null || $decoded === []) {
                continue;
            }
            if (isset($decoded[0]) && is_array($decoded[0])) {
                $data = array_merge($data, $decoded);
            } else {
                $data[] = $decoded;
            }
        }

        Logger::debug("Synchronized $type: " . count($data) . " transactions");
        return array_values($data);
    }
}
