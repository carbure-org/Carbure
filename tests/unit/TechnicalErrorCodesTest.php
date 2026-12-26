<?php

use Carbure\Lib\ApiError;
use Carbure\Lib\BackupData;
use Carbure\Lib\BankFile;
use Carbure\Lib\Config;
use Carbure\Lib\Mailer;
use Carbure\Lib\PushRelay;
use Carbure\Lib\Webservice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The technical errors that a user meets in the portal carry a stable code and their
 * values, which the clients translate (#698)
 */
class TechnicalErrorCodesTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::set('smtp_host', '');
        Config::set('push_api_key', '');
    }

    /**
     * @return array<string, array{callable, string, array}> What fails, its code and its values
     */
    public static function failures(): array
    {
        return [
            'empty bank file' => [fn() => BankFile::parse(" \n", 'x.csv'), 'import_file_empty', []],
            'large bank file' => [fn() => BankFile::parse(str_repeat('x', BankFile::MAX_SIZE + 1), 'x.csv'),
                'import_file_too_large', ['size' => round(BankFile::MAX_SIZE / 1000000, 1)]],
            'unknown columns' => [fn() => BankFile::parse("a;b;c\n1;2;3\n", 'x.csv'), 'import_columns_missing', []],
            'invalid CAMT' => [fn() => BankFile::parse('<Document><BkToCstmrStmt><Ntry>', 'x.xml'), 'import_xml_invalid', []],
            'backup: not a list' => [fn() => BackupData::validate('budgets', ['a' => []]), 'backup_dataset_invalid', ['dataset' => 'budgets']],
            'backup: unknown dataset' => [fn() => BackupData::validate('nope', []), 'backup_dataset_unknown', ['datasets' => 'nope']],
            'backup: invalid row' => [fn() => BackupData::validate('budgets', [42]), 'backup_row_invalid',
                ['dataset' => 'budgets', 'row' => 1, 'cause' => 'an object is expected']],
            'no SMTP server' => [fn() => Mailer::send('to@example.com', 'Subject', 'Body'), 'smtp_not_configured', []],
            'no push key' => [fn() => PushRelay::rotate(), 'push_no_api_key', []],
        ];
    }

    #[DataProvider('failures')]
    public function testCodeAndValues(callable $fails, string $code, array $params)
    {
        Config::set('smtp_host', '');
        Config::set('push_api_key', '');
        try {
            $fails();
            $this->fail('No error');
        } catch (ApiError $e) {
            $this->assertSame($code, $e->getErrorCode());
            $this->assertSame($params, $e->getParams());
        }
    }

    public function testAnErrorOfAFileOfTheServerStaysAnError500()
    {
        $this->assertSame(500, Webservice::status(new ApiError('Not writable', 500, 'config_not_writable')));
        $this->assertSame(400, Webservice::status(new ApiError('Unreachable', 502, 'push_unreachable')));
        $this->assertSame(409, Webservice::status(new ApiError('Migrations', 409, 'migration_pending')));
    }
}
