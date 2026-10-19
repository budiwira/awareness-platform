<?php

use App\Support\RichContentSanitizer;

test('script tags dilucuti', function () {
    $out = RichContentSanitizer::clean('<p>Halo</p><script>alert(1)</script>');
    expect($out)->not->toContain('<script>');
    expect($out)->toContain('Halo');
});

test('event handler on* dilucuti', function () {
    $out = RichContentSanitizer::clean('<img src="https://example.com/x.png" onerror="alert(1)">');
    expect($out)->not->toContain('onerror');
});

test('external image HTTPS dipertahankan untuk kompatibilitas', function () {
    $out = RichContentSanitizer::clean('<img src="https://cdn.example.com/lesson.png" alt="Materi">');

    expect($out)->toContain('https://cdn.example.com/lesson.png')
        ->toContain('alt="Materi"');
});

test('image URI executable dilucuti', function (string $uri) {
    $out = RichContentSanitizer::clean('<img src="'.$uri.'" alt="Tidak aman">');

    expect($out)->not->toContain($uri);
})->with([
    'javascript:alert(1)',
    'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
]);

test('javascript uri dilucuti', function () {
    $out = RichContentSanitizer::clean('<a href="javascript:alert(1)">klik</a>');
    expect($out)->not->toContain('javascript:');
});

test('iframe youtube diizinkan', function () {
    $out = RichContentSanitizer::clean('<iframe src="https://www.youtube.com/embed/abc123"></iframe>');
    expect($out)->toContain('iframe');
    expect($out)->toContain('youtube.com/embed/abc123');
});

test('iframe vimeo diizinkan', function () {
    $out = RichContentSanitizer::clean('<iframe src="https://player.vimeo.com/video/123456"></iframe>');
    expect($out)->toContain('player.vimeo.com/video/123456');
});

test('iframe domain liar ditolak', function () {
    $out = RichContentSanitizer::clean('<iframe src="https://evil.example.com/x"></iframe>');
    expect($out)->not->toContain('evil.example.com');
});

test('format word dasar dipertahankan', function () {
    $html = '<h2>Judul</h2><p>Teks <strong>tebal</strong> <em>miring</em> <u>garis</u></p><ul><li>item 1</li><li>item 2</li></ul><ol><li>pertama</li></ol>';
    $out = RichContentSanitizer::clean($html);
    expect($out)->toContain('<h2>')
        ->and($out)->toContain('<strong>')
        ->and($out)->toContain('<em>')
        ->and($out)->toContain('<li>')
        ->and($out)->toContain('<ol>');
});

test('iframe nocookie dipertahankan tanpa atribut berbahaya', function () {
    $url = 'https://www.youtube-nocookie.com/embed/abc123?rel=0';
    $out = RichContentSanitizer::clean('<iframe src="'.$url.'" width="640" height="360" allow="camera; microphone" allowfullscreen onload="alert(1)" srcdoc="unsafe"></iframe>');
    expect($out)->toContain($url)->toContain('width="640"')
        ->not->toContain('allow=')->not->toContain('allowfullscreen')
        ->not->toContain('onload')->not->toContain('srcdoc');
});

test('iframe hanya menerima URL embed HTTPS yang diizinkan', function ($url) {
    $out = RichContentSanitizer::clean('<iframe src="'.$url.'"></iframe>');
    expect($out)->not->toContain('<iframe');
})->with([
    'http://www.youtube.com/embed/abc123',
    '//www.youtube.com/embed/abc123',
    'https://www.youtube.com.evil.test/embed/abc123',
    'https://www.youtube.com@evil.test/embed/abc123',
    'https://www.youtube.com/watch?v=abc123',
    'https://www.youtube-nocookie.com/watch?v=abc123',
    'https://vimeo.com/123456',
    'https://player.vimeo.com/video/not-a-number',
    'https://www.youtube.com/embed/',
    'https://www.youtube.com/embed/abc123/extra',
    'javascript:alert(1)',
]);

test('paragraf kosong Quill berurutan dinormalisasi tanpa menghapus konten bermakna', function () {
    $out = RichContentSanitizer::clean('<p>Awal</p><p><br></p><p><br></p><p>Berikutnya</p>');

    expect($out)->toContain('<p>Awal</p>')
        ->toContain('<p>Berikutnya</p>')
        ->and(substr_count($out, '<p><br'))
        ->toBeLessThanOrEqual(1);
});

test('normalisasi paragraf kosong tidak merusak image atau iframe', function () {
    $out = RichContentSanitizer::clean(
        '<p><br></p><p><br></p><img src="/platform/media/lesson.png" alt="Materi">'.
        '<iframe src="https://www.youtube.com/embed/abc123"></iframe>'
    );

    expect($out)->toContain('/platform/media/lesson.png')
        ->toContain('https://www.youtube.com/embed/abc123');
});

test('konten rich TTX menggunakan allowlist sempit dan menormalkan tautan tab baru', function () {
    $html = '<h2 class="hero">Insiden</h2><p style="color:red">Klik <strong>panduan</strong> '.
        '<a href="https://example.com/runbook" target="_blank" onclick="alert(1)">di sini</a></p>'.
        '<img src=x onerror="alert(2)"><iframe src="https://www.youtube.com/embed/abc123"></iframe>'.
        '<svg onload="alert(3)"><circle /></svg><form><input autofocus onfocus="alert(4)"></form>'.
        '<script>window.__ttxXssExecuted=true</script>';

    $out = RichContentSanitizer::cleanTtxRichContent($html);

    expect($out)->toContain('<h2>Insiden</h2>')
        ->toContain('<strong>panduan</strong>')
        ->toContain('href="https://example.com/runbook"')
        ->toContain('target="_blank"')
        ->toContain('rel="noopener noreferrer"')
        ->not->toContain('class=')
        ->not->toContain('style=')
        ->not->toContain('onclick')
        ->not->toContain('<img')
        ->not->toContain('<iframe')
        ->not->toContain('<svg')
        ->not->toContain('<form')
        ->not->toContain('<script');
});

test('konten rich TTX menolak elemen dan protokol berbahaya', function (string $payload, string $forbidden) {
    $out = RichContentSanitizer::cleanTtxRichContent($payload);

    expect(strtolower($out))->not->toContain(strtolower($forbidden));
})->with([
    'javascript URI' => ['<a href="javascript:alert(1)">tautan</a>', 'javascript:'],
    'mixed-case javascript URI' => ['<a href="JaVaScRiPt:alert(1)">tautan</a>', '<a'],
    'encoded javascript URI' => ['<a href="&#106;&#97;vascript:alert(1)">tautan</a>', '<a'],
    'data URI' => ['<a href="data:text/html;base64,WA==">tautan</a>', 'data:'],
    'vbscript URI' => ['<a href="vbscript:msgbox(1)">tautan</a>', '<a'],
    'protocol-relative URI' => ['<a href="//evil.example/x">tautan</a>', 'href='],
    'object' => ['<object data="https://evil.example/x"></object>', '<object'],
    'embed' => ['<embed src="https://evil.example/x">', '<embed'],
    'math' => ['<math><mi onmouseover="alert(1)">x</mi></math>', '<math'],
    'base' => ['<base href="https://evil.example/">teks', '<base'],
    'meta' => ['<meta http-equiv="refresh" content="0;url=https://evil.example">teks', '<meta'],
]);

test('tautan TTX tanpa href aman diubah menjadi teks biasa', function () {
    $out = RichContentSanitizer::cleanTtxRichContent(
        '<p><a href="javascript:alert(1)">tautan berbahaya</a></p>'
    );

    expect($out)->toContain('tautan berbahaya')->not->toContain('<a');
});

test('markup TTX bersarang yang malformed dinormalisasi tanpa atribut aktif', function () {
    $out = RichContentSanitizer::cleanTtxRichContent(
        '<p><strong>aman<em>bersarang</strong></em><img src=x onerror="alert(1)"><blockquote onclick="alert(2)">kutipan'
    );

    expect($out)->toContain('<strong>aman<em>bersarang</em></strong>')
        ->toContain('<blockquote>kutipan</blockquote>')
        ->not->toContain('onerror')
        ->not->toContain('onclick')
        ->not->toContain('<img');
});

test('konten rich CTF mempertahankan markup teks sempit dan tautan aman', function () {
    $out = RichContentSanitizer::cleanCtfRichContent(
        '<h2>Analisis</h2><p><strong>Penting</strong> dan <em>konteks</em>.</p><ul><li>Langkah</li></ul><blockquote>Pelajaran</blockquote><a href="https://example.com" target="_blank">Referensi</a>'
    );

    expect($out)
        ->toContain('<h2>Analisis</h2>')
        ->toContain('<strong>Penting</strong>')
        ->toContain('<em>konteks</em>')
        ->toContain('<ul><li>Langkah</li></ul>')
        ->toContain('<blockquote>Pelajaran</blockquote>')
        ->toContain('href="https://example.com"')
        ->toContain('rel="noopener noreferrer"');
});

test('konten rich CTF menghapus active content media handler dan tautan tidak aman', function () {
    $out = RichContentSanitizer::cleanCtfRichContent(
        '<script>alert(1)</script><p onclick="alert(2)">Aman</p><a href="javascript:alert(3)">Buruk</a><a href="data:text/html,x">Data</a><img src="https://example.com/x.png" onerror="alert(4)"><iframe src="https://www.youtube.com/embed/abc"></iframe>'
    );

    expect($out)
        ->toContain('<p>Aman</p>')
        ->not->toContain('<script')
        ->not->toContain('onclick')
        ->not->toContain('javascript:')
        ->not->toContain('data:text')
        ->not->toContain('<img')
        ->not->toContain('<iframe');
});
