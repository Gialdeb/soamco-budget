<?php

use App\Models\User;
use App\Services\Automation\Backups\BackupRetentionService;
use App\Services\Automation\Backups\FullBackupService;
use App\Services\Automation\Backups\UserBackupService;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('public');
});

function g4Invoke(object $object, string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod($object, $method))->invoke($object, ...$arguments);
}

/** Simulates an export volume that opens files but fails to write or flush them. */
class G4FaultyStream
{
    public static string $fault = '';

    public $context;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        return static::$fault === 'write' ? 0 : strlen($data);
    }

    public function stream_flush(): bool
    {
        return static::$fault !== 'flush';
    }

    public function stream_close(): void {}
}

/** An archive that fails at one chosen step. */
class G4FaultyArchive extends ZipArchive
{
    public function __construct(private string $fault, private string $publishTarget = '') {}

    public function open(string $filename, int $flags = 0): bool|int
    {
        return $this->fault === 'open' ? ZipArchive::ER_OPEN : parent::open($filename, $flags);
    }

    public function addFromString(string $name, string $content, int $flags = ZipArchive::FL_OVERWRITE): bool
    {
        return $this->fault === 'manifest' ? false : parent::addFromString($name, $content, $flags);
    }

    public function addFile(string $filepath, string $entryname = '', int $start = 0, int $length = 0, int $flags = ZipArchive::FL_OVERWRITE): bool
    {
        $rejected = ($this->fault === 'table' && str_starts_with($entryname, 'database/'))
            || ($this->fault === 'file' && str_starts_with($entryname, 'storage/'))
            || ($this->fault === 'asset' && str_starts_with($entryname, 'assets/'));

        return $rejected ? false : parent::addFile($filepath, $entryname, $start, $length, $flags);
    }

    public function close(): bool
    {
        if ($this->fault === 'publish') {
            File::ensureDirectoryExists($this->publishTarget.'/occupied');
        }
        $closed = parent::close();

        return $this->fault === 'close' ? false : $closed;
    }
}

function g4FullBackup(string $fault, string $publishTarget = ''): FullBackupService
{
    return new class($fault, $publishTarget) extends FullBackupService
    {
        public function __construct(private string $fault, private string $publishTarget) {}

        protected function newArchive(): ZipArchive
        {
            return new G4FaultyArchive($this->fault, $this->publishTarget);
        }
    };
}

test('every archive failure aborts the full backup without publishing an archive', function (string $fault, string $message) {
    $this->freezeSecond();
    Storage::disk('local')->put('documents/a.txt', 'a');
    $target = Storage::disk('local')->path('backups/full/full-backup-'.now()->format('Ymd_His').'.zip');
    $level = error_reporting(error_reporting() & ~E_WARNING);

    try {
        expect(fn () => g4FullBackup($fault, $target)->run())->toThrow(RuntimeException::class, $message);
    } finally {
        error_reporting($level);
    }

    expect(is_file($target))->toBeFalse();
})->with([
    ['open', 'Unable to create full backup archive.'],
    ['manifest', 'Unable to add backup manifest.'],
    ['table', 'Unable to add backup table:'],
    ['file', 'Unable to add backup file: documents/a.txt'],
    ['asset', 'Unable to add backup asset: apple-touch-icon.png'],
    ['close', 'Unable to finalize full backup archive.'],
    ['publish', 'Unable to publish full backup archive.'],
]);

test('a temporary directory that cannot be removed is reported', function () {
    File::shouldReceive('deleteDirectory')->once()->andReturnUsing(function (string $directory): bool {
        (new Filesystem)->deleteDirectory($directory);

        return false;
    });

    app(FullBackupService::class)->run();
})->throws(RuntimeException::class, 'Unable to remove backup temporary directory.');

test('table export failures name the problem', function (string $fault, string $message) {
    stream_wrapper_register('g4export', G4FaultyStream::class);
    G4FaultyStream::$fault = $fault;

    try {
        expect(fn () => g4Invoke(app(FullBackupService::class), 'exportDatabase', 'g4export://dir'))->toThrow(RuntimeException::class, $message);
    } finally {
        stream_wrapper_unregister('g4export');
    }
})->with([
    ['write', 'Unable to write backup table export.'],
    ['flush', 'Unable to flush export for table:'],
]);

test('an existing export file is never overwritten', function () {
    $directory = sys_get_temp_dir().'/g4-export-'.bin2hex(random_bytes(6));
    mkdir($directory);
    file_put_contents($directory.'/0.json', 'keep');
    $level = error_reporting(error_reporting() & ~E_WARNING);

    try {
        expect(fn () => g4Invoke(app(FullBackupService::class), 'exportDatabase', $directory))->toThrow(RuntimeException::class, 'Unable to create export for table:')
            ->and(file_get_contents($directory.'/0.json'))->toBe('keep');
    } finally {
        error_reporting($level);
        File::deleteDirectory($directory);
    }
});

test('the temporary directory must be creatable', function () {
    // mkdir warns first under Laravel's handler; silence it to reach the explicit guard.
    $service = new class extends FullBackupService
    {
        protected function temporaryDirectoryRoot(): string
        {
            return '/dev/null';
        }
    };
    $level = error_reporting(error_reporting() & ~E_WARNING);

    try {
        expect(fn () => $service->run())->toThrow(RuntimeException::class, 'Unable to create backup temporary directory.');
    } finally {
        error_reporting($level);
    }
});

test('postgres tables are listed from the public schema', function () {
    $real = DB::getFacadeRoot();
    DB::shouldReceive('getDriverName')->andReturn('pgsql');
    DB::shouldReceive('select')->once()->with(Mockery::pattern('/from pg_tables/'))->andReturn([(object) ['tablename' => 'users']]);

    try {
        expect(g4Invoke(app(FullBackupService::class), 'tableNames'))->toBe(['users']);
    } finally {
        DB::swap($real);
    }
});

test('unreadable stored files are left out of the archive', function () {
    Storage::disk('local')->put('documents/secret.txt', 'secret');
    Storage::disk('local')->put('documents/open.txt', 'open');
    chmod(Storage::disk('local')->path('documents/secret.txt'), 0000);

    try {
        $result = app(FullBackupService::class)->run();
    } finally {
        chmod(Storage::disk('local')->path('documents/secret.txt'), 0600);
    }
    $zip = new ZipArchive;
    $zip->open($result['absolute_path']);

    expect($zip->locateName('storage/local/documents/open.txt'))->not->toBeFalse()
        ->and($zip->locateName('storage/local/documents/secret.txt'))->toBeFalse();
    $zip->close();
})->skip(fn () => function_exists('posix_geteuid') && posix_geteuid() === 0, 'root can read every file');

test('backups refuse to run without the zip extension', function (string $class) {
    $service = $class === FullBackupService::class
        ? new class extends FullBackupService
        {
            protected function zipArchiveAvailable(): bool
            {
                return false;
            }
        }
    : new class extends UserBackupService
    {
        protected function zipArchiveAvailable(): bool
        {
            return false;
        }
    };

    expect(fn () => $service->run())->toThrow(RuntimeException::class, 'PHP zip extension is required');
})->with([FullBackupService::class, UserBackupService::class]);

test('a user backup fails when the archive cannot be opened', function () {
    $this->freezeSecond();
    File::ensureDirectoryExists(Storage::disk('local')->path('backups/users/user-backup-'.now()->format('Ymd_His').'.zip/occupied'));

    app(UserBackupService::class)->run();
})->throws(RuntimeException::class, 'Unable to create user backup archive.');

test('user snapshots normalise both models and plain records', function () {
    $user = User::factory()->create();

    $records = g4Invoke(app(UserBackupService::class), 'normalizeCollection', [(object) ['a' => 1], $user]);

    expect($records[0])->toBe(['a' => 1])
        ->and($records[1])->toHaveKey('email', $user->email)
        ->and($records[1])->not->toHaveKey('password');
});

test('retention can be switched off globally or per target', function (string $key) {
    Storage::disk('local')->put('backups/full/full-backup-old.zip', 'x');
    touch(Storage::disk('local')->path('backups/full/full-backup-old.zip'), now()->subYears(2)->getTimestamp());
    config()->set($key, false);

    expect(app(BackupRetentionService::class)->run()['deleted_count'])->toBe(0);
    Storage::disk('local')->assertExists('backups/full/full-backup-old.zip');
})->with(['automation.backups.retention.enabled', 'automation.backups.retention.full.enabled']);

test('retention only manages archives inside a configured directory', function () {
    $service = app(BackupRetentionService::class);

    expect(g4Invoke($service, 'isManagedBackupPath', 'full-backup-a.zip', '', 'full-backup-'))->toBeFalse()
        ->and(g4Invoke($service, 'isManagedBackupPath', 'elsewhere/full-backup-a.zip', 'backups/full', 'full-backup-'))->toBeFalse()
        ->and(g4Invoke($service, 'isManagedBackupPath', 'backups/full/full-backup-a.zip', 'backups/full', 'full-backup-'))->toBeTrue();
});

test('an expired archive that cannot be deleted stops the cleanup loudly', function () {
    $disk = Mockery::mock();
    $disk->shouldReceive('allFiles')->andReturn(['backups/full/full-backup-old.zip']);
    $disk->shouldReceive('lastModified')->andReturn(0);
    $disk->shouldReceive('delete')->andReturnFalse();
    Storage::shouldReceive('disk')->andReturn($disk);
    config()->set('automation.backups.full.directory', 'backups/full');

    app(BackupRetentionService::class)->run();
})->throws(RuntimeException::class, 'Unable to delete expired backup archive');
