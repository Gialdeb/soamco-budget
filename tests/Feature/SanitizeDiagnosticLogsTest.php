<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

test('objects in log context are reduced to their class name', function () {
    $path = sys_get_temp_dir().'/g3-sanitize-'.Str::uuid().'.log';
    config(['logging.channels.single.path' => $path]);
    Log::forgetChannel('single');

    Log::channel('single')->info('Object context', ['payload' => (object) ['private' => 'value-sentinel']]);

    $contents = File::get($path);
    File::delete($path);
    Log::forgetChannel('single');

    expect($contents)->toContain('{"class":"stdClass"}')
        ->and($contents)->not->toContain('value-sentinel');
});
