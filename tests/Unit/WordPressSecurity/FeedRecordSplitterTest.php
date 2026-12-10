<?php

declare(strict_types=1);

use App\Domains\WordPressSecurity\Intel\FeedRecordSplitter;

function feedFile(string $json): string
{
    $path = tempnam(sys_get_temp_dir(), 'wf');
    file_put_contents($path, $json);

    return $path;
}

it('yields each record of the feed by id', function () {
    $tricky = 'Braces { "a": "}" } and a backslash \\ and a quote "';
    $json = json_encode([
        'aaa' => ['id' => 'aaa', 'title' => 'First', 'description' => $tricky],
        'bbb' => ['id' => 'bbb', 'title' => 'Second', 'software' => [['slug' => 'x', 'affected_versions' => ['*' => ['from_version' => '*']]]]],
    ], JSON_PRETTY_PRINT);

    $records = iterator_to_array((new FeedRecordSplitter(chunkSize: 7))->records(feedFile($json)));

    expect(array_keys($records))->toBe(['aaa', 'bbb'])
        ->and($records['aaa']['description'])->toBe($tricky)
        ->and($records['bbb']['software'][0]['slug'])->toBe('x');
});

it('yields nothing for an empty feed', function () {
    expect(iterator_to_array((new FeedRecordSplitter)->records(feedFile('{}'))))->toBe([]);
});

it('refuses a file that is not a JSON object', function () {
    iterator_to_array((new FeedRecordSplitter)->records(feedFile('<html>Forbidden</html>')));
})->throws(UnexpectedValueException::class);
