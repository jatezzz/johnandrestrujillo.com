<?php

declare(strict_types=1);

/*
 * Zero-dependency test runner (the shared host has no Composer): php tests/run.php
 * Exit status 1 when any test fails.
 */

$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';

use Portfolio\App;
use Portfolio\Captcha;
use Portfolio\Contact;
use Portfolio\Content;
use Portfolio\Response;

$failed = 0;
$passed = 0;

function test(string $name, callable $body): void
{
    global $failed, $passed;
    try {
        $body();
        $passed++;
        fwrite(STDOUT, "ok    {$name}\n");
    } catch (Throwable $error) {
        $failed++;
        fwrite(STDOUT, "FAIL  {$name}\n      {$error->getMessage()}\n");
    }
}

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function app(array $overrides = []): App
{
    static $varDir = null;
    $varDir ??= sys_get_temp_dir() . '/portfolio-test-' . bin2hex(random_bytes(4));

    return new App(dirname(__DIR__), $overrides + [
        'env' => 'production',
        'base_url' => 'https://example.test',
        'noindex' => false,
        'mail_mode' => 'log',
        'form_secret' => 'test-secret',
        'var_dir' => $varDir,
        'revision' => '',
    ]);
}

function dom(string $html): DOMDocument
{
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET);
    libxml_clear_errors();

    return $doc;
}

/** Structure of a decoded JSON value: keys, list lengths and scalar types. */
function shape(mixed $value): mixed
{
    if (!is_array($value)) {
        return gettype($value);
    }
    if (array_is_list($value)) {
        return array_map('shape', $value);
    }
    ksort($value);

    return array_map('shape', $value);
}

// ---------- Content ----------

test('content files share one shape in every language', function () use ($root): void {
    $en = Content::load($root, 'en');
    $es = Content::load($root, 'es');
    expect(shape($en) === shape($es), 'en.json and es.json differ in structure (keys, list lengths or types)');
});

test('pins: unique ids, seven per side, every pin has evidence', function () use ($root): void {
    foreach (Content::LANGS as $lang) {
        $c = Content::load($root, $lang);
        $ids = array_column($c['pins'], 'id');
        expect(count($ids) === count(array_unique($ids)), "{$lang}: duplicate pin id");
        $sides = Content::pinSides($c);
        expect(count($sides['left']) === 7 && count($sides['right']) === 7, "{$lang}: the chip needs 7 pins per side");
        foreach (Content::evidence($c) as $pin => $items) {
            expect($items !== [], "{$lang}: pin {$pin} has no evidence");
        }
    }
});

test('ids and tags match across languages', function () use ($root): void {
    $collect = static function (array $c): array {
        $out = [array_column($c['pins'], 'id')];
        foreach ($c['experience']['items'] as $item) {
            $out[] = $item['id'];
            $out[] = array_map(static fn ($h) => $h['tags'], $item['highlights'] ?? []);
            foreach ($item['engagements'] ?? [] as $g) {
                $out[] = [$g['id'], array_map(static fn ($h) => $h['tags'], $g['highlights'])];
            }
        }
        $out[] = array_map(static fn ($r) => [$r['name'], $r['url'], $r['tags'], $r['stars']], $c['code']['repos']);
        $out[] = array_map(static fn ($d) => $d['tags'], $c['education']['degrees']);

        return $out;
    };
    expect($collect(Content::load($root, 'en')) === $collect(Content::load($root, 'es')), 'ids, tags or repo data differ between en and es');
});

test('no empty strings in content', function () use ($root): void {
    foreach (Content::LANGS as $lang) {
        $content = Content::load($root, $lang);
        array_walk_recursive($content, static function ($value, $key) use ($lang): void {
            expect(!is_string($value) || trim($value) !== '', "{$lang}: empty string at key {$key}");
        });
    }
});

// ---------- Routes and headers ----------

test('home pages render in each language with alternates', function (): void {
    foreach (['/' => 'en', '/es/' => 'es'] as $path => $lang) {
        $response = app()->handle('GET', $path);
        expect($response->status === 200, "{$path}: status {$response->status}");
        expect(str_contains($response->body, '<html lang="' . $lang . '">'), "{$path}: wrong lang attribute");
        expect(str_contains($response->body, 'hreflang="es" href="https://example.test/es/"'), "{$path}: missing es alternate");
        expect(str_contains($response->body, 'rel="canonical" href="https://example.test' . $path . '"'), "{$path}: wrong canonical");
    }
});

test('case pages render in each language with their own alternates', function (): void {
    foreach (['/work/ai-platform/' => ['en', '/es/trabajo/ai-platform/'], '/es/trabajo/code-on-the-go/' => ['es', '/work/code-on-the-go/']] as $path => [$lang, $other]) {
        $r = app()->handle('GET', $path);
        expect($r->status === 200, "{$path}: status {$r->status}");
        expect(str_contains($r->body, '<html lang="' . $lang . '">'), "{$path}: wrong lang attribute");
        expect(str_contains($r->body, 'rel="canonical" href="https://example.test' . $path . '"'), "{$path}: wrong canonical");
        expect(str_contains($r->body, 'href="https://example.test' . $other . '"'), "{$path}: missing the other language's alternate");
        expect(str_contains($r->body, 'class="lang-switch" data-magnetic href="' . $other . '"'), "{$path}: language switch should open the same case");
        expect(str_contains($r->body, '<meta property="og:type" content="article">'), "{$path}: og:type should be article");
    }
    $r = app()->handle('GET', '/work/ai-platform');
    expect($r->status === 301 && $r->header('Location') === '/work/ai-platform/', 'a case without the trailing slash redirects');
    expect(app()->handle('GET', '/work/unknown/')->status === 404, 'an unknown case is a 404');
    expect(app()->handle('POST', '/work/ai-platform/')->status === 405, 'POST to a case is 405');
    $home = app()->handle('GET', '/')->body;
    expect(str_contains($home, 'href="/work/ai-platform/"'), 'the home page links to each case');
});

test('cases: an optional search title and description replace the defaults', function (): void {
    $es = app()->handle('GET', '/es/trabajo/code-on-the-go/')->body;
    expect(str_contains($es, '<title>Code on the Go: IDE de Android con agente de IA sin Internet</title>'), 'the Spanish case uses its search title');
    expect(str_contains($es, 'name="description" content="Cómo funciona el agente de IA de Code on the Go'), 'the Spanish case uses its search description');
    $ai = app()->handle('GET', '/work/ai-platform/')->body;
    expect(str_contains($ai, ' | John Andrés Trujillo</title>'), 'a case without a search title keeps the default');
});

test('notes: the index and each article render, with redirects and 404s', function (): void {
    $slug = 'code-on-the-go-ai-agent-on-the-phone';

    $index = app()->handle('GET', '/notes/');
    expect($index->status === 200, '/notes/ status ' . $index->status);
    expect(str_contains($index->body, '<html lang="en">'), '/notes/ is English');
    expect(str_contains($index->body, 'rel="canonical" href="https://example.test/notes/"'), '/notes/ canonical');
    expect(str_contains($index->body, 'href="/notes/' . $slug . '/"'), '/notes/ links to the article');

    $note = app()->handle('GET', '/notes/' . $slug . '/');
    expect($note->status === 200, 'note status ' . $note->status);
    expect(str_contains($note->body, '<html lang="en">'), 'note is English');
    expect(str_contains($note->body, 'rel="canonical" href="https://example.test/notes/' . $slug . '/"'), 'note canonical');
    expect(str_contains($note->body, '<meta property="og:type" content="article">'), 'note og:type should be article');
    expect(str_contains($note->body, '"@type":"BlogPosting"'), 'note has BlogPosting JSON-LD');
    expect(str_contains($note->body, '<pre class="note__code"><code>'), 'note renders its code block');
    expect(str_contains($note->body, 'href="/work/code-on-the-go/"'), 'note links to its case study');
    expect(str_contains($note->body, 'class="note__tldr"'), 'note renders its TL;DR');
    expect(substr_count($note->body, '<svg class="note-dg"') === 2, 'note inlines both diagrams, found ' . substr_count($note->body, '<svg class="note-dg"'));
    expect(substr_count($note->body, '<figcaption') === 2, 'note renders both figure captions');
    expect(str_contains($note->body, 'href="/notes/' . $slug . '.md"'), 'note links to its Markdown version');

    $r = app()->handle('GET', '/notes/' . $slug);
    expect($r->status === 301 && $r->header('Location') === '/notes/' . $slug . '/', 'a note without the trailing slash redirects');
    expect(app()->handle('GET', '/notes')->status === 301, '/notes redirects to /notes/');
    expect(app()->handle('GET', '/notes/does-not-exist/')->status === 404, 'an unknown note is a 404');
    expect(app()->handle('POST', '/notes/' . $slug . '/')->status === 405, 'POST to a note is 405');

    expect(str_contains(app()->handle('GET', '/')->body, 'href="/notes/"'), 'the English nav links to /notes/');
    expect(str_contains(app()->handle('GET', '/es/')->body, 'href="/notes/"'), 'the Spanish nav also links to /notes/ (English)');
});

test('notes: the on-chain note renders its diagram, code and links', function (): void {
    $slug = 'fake-recruiter-malware-onchain-trail';
    $note = app()->handle('GET', '/notes/' . $slug . '/');
    expect($note->status === 200, 'on-chain note status ' . $note->status);
    expect(substr_count($note->body, '<svg class="note-dg"') === 1, 'on-chain note inlines its diagram');
    expect(str_contains($note->body, 'href="https://polygonscan.com/address/0x5C00998365A57CD53AB5Ea2963689a158dff6301"'), 'on-chain note links the contract');
    expect(!preg_match('/\b13\.140\.\d+\.\d+/', $note->body), 'on-chain note masks the server addresses');
    $md = app()->handle('GET', '/notes/' . $slug . '.md');
    expect($md->status === 200 && str_contains($md->body, "```solidity\n"), 'on-chain note .md fences the Solidity block');
    $index = app()->handle('GET', '/notes/')->body;
    expect(strpos($index, $slug) < strpos($index, 'code-on-the-go-ai-agent-on-the-phone'), 'the newest note is listed first');
});

test('notes: the Markdown version renders from the same blocks', function (): void {
    $slug = 'code-on-the-go-ai-agent-on-the-phone';

    $md = app()->handle('GET', '/notes/' . $slug . '.md');
    expect($md->status === 200, '.md status ' . $md->status);
    expect(str_starts_with((string) $md->header('Content-Type'), 'text/markdown'), '.md is served as markdown');
    expect(str_starts_with($md->body, '# A coding agent on the phone'), '.md starts with the title');
    expect(str_contains($md->body, '## One router'), '.md keeps the section headings');
    expect(str_contains($md->body, '## In short'), '.md renders the TL;DR');
    expect(str_contains($md->body, "```kotlin\n"), '.md fences the code block as kotlin');
    expect(str_contains($md->body, '*Figure — '), '.md keeps the diagram captions');
    expect(str_contains($md->body, '[Code on the Go](https://github.com/appdevforall/CodeOnTheGo)'), '.md renders links');
    expect(str_contains($md->body, '[`ContextSizePolicy.kt`](https://github.com/appdevforall/'), '.md renders code-styled links with backticks');

    expect(app()->handle('GET', '/notes/does-not-exist.md')->status === 404, 'an unknown .md note is a 404');
    expect(app()->handle('POST', '/notes/' . $slug . '.md')->status === 405, 'POST to a .md note is 405');
});

test('redirects, 404s and method checks', function (): void {
    $r = app()->handle('GET', '/es');
    expect($r->status === 301 && $r->header('Location') === '/es/', '/es should redirect to /es/');
    $r = app()->handle('GET', '/missing');
    expect($r->status === 404 && str_contains($r->body, 'lang="en"'), 'unknown path should be an English 404');
    $r = app()->handle('GET', '/es/falta');
    expect($r->status === 404 && str_contains($r->body, 'lang="es"'), 'unknown /es/ path should be a Spanish 404');
    $r = app()->handle('DELETE', '/');
    expect($r->status === 405, 'DELETE / should be 405');
    $r = app()->handle('HEAD', '/');
    expect($r->status === 200, 'HEAD / should be 200');
});

test('security headers on every response', function (): void {
    foreach (['/', '/missing', '/robots.txt', '/es'] as $path) {
        $r = app()->handle('GET', $path);
        expect(str_contains((string) $r->header('Content-Security-Policy'), "script-src 'self'"), "{$path}: CSP missing");
        expect($r->header('X-Content-Type-Options') === 'nosniff', "{$path}: nosniff missing");
        expect($r->header('X-Frame-Options') === 'DENY', "{$path}: X-Frame-Options missing");
        expect($r->header('Strict-Transport-Security') !== null, "{$path}: HSTS missing in production");
    }
    $staging = app(['env' => 'staging', 'noindex' => true])->handle('GET', '/');
    expect($staging->header('X-Robots-Tag') === 'noindex, nofollow', 'staging must send noindex');
    expect($staging->header('Strict-Transport-Security') === null, 'staging must not send HSTS');
    expect($staging->header('Cache-Control') === 'no-store', 'staging must not be cached');
    expect(str_contains($staging->body, 'stage-banner'), 'staging shows its banner');
});

test('robots.txt and sitemap.xml', function (): void {
    $robots = app()->handle('GET', '/robots.txt')->body;
    expect(str_contains($robots, 'Sitemap: https://example.test/sitemap.xml'), 'production robots.txt lists the sitemap');
    $closed = app(['noindex' => true])->handle('GET', '/robots.txt')->body;
    expect(str_contains($closed, 'Disallow: /'), 'staging robots.txt disallows everything');
    $sitemap = app()->handle('GET', '/sitemap.xml');
    expect(simplexml_load_string($sitemap->body) !== false, 'sitemap is valid XML');
    expect(substr_count($sitemap->body, '<loc>') === 11, 'sitemap lists the home, the two case pages and Under the hood in both languages, plus the English-only Notes index and both notes');
    expect(str_contains($sitemap->body, '<loc>https://example.test/notes/fake-recruiter-malware-onchain-trail/</loc>'), 'sitemap lists the second note');
    expect(str_contains($sitemap->body, '<loc>https://example.test/es/trabajo/code-on-the-go/</loc>'), 'sitemap lists the Spanish case pages');
    expect(str_contains($sitemap->body, '<loc>https://example.test/notes/</loc>'), 'sitemap lists the Notes index');
    expect(str_contains($sitemap->body, '<loc>https://example.test/notes/code-on-the-go-ai-agent-on-the-phone/</loc>'), 'sitemap lists the first note');
    $dates = json_decode((string) file_get_contents(__DIR__ . '/../content/page-updates.json'), true, 64, JSON_THROW_ON_ERROR);
    $xml = simplexml_load_string($sitemap->body);
    foreach ($xml->url as $entry) {
        $path = substr((string) $entry->loc, strlen('https://example.test'));
        expect((string) $entry->lastmod === ($dates[$path] ?? null), 'sitemap lastmod matches the substantial update date of ' . $path);
    }
    expect(count($dates) === 11, 'every sitemap URL has a dated entry');
    expect($dates['/'] !== $dates['/work/ai-platform/'], 'home updates do not change case study dates');
});

// ---------- HTML hygiene ----------

test('HTML: unique ids, working anchors, one h1, no inline styles or scripts', function (): void {
    foreach (['/', '/es/', '/work/ai-platform/', '/es/trabajo/code-on-the-go/', '/under-the-hood/', '/es/bajo-el-capo/', '/notes/', '/notes/code-on-the-go-ai-agent-on-the-phone/', '/notes/fake-recruiter-malware-onchain-trail/'] as $path) {
        $html = app()->handle('GET', $path)->body;
        $doc = dom($html);
        $xpath = new DOMXPath($doc);

        $ids = [];
        foreach ($xpath->query('//*[@id]') as $node) {
            $id = $node->getAttribute('id');
            expect(!isset($ids[$id]), "{$path}: duplicate id {$id}");
            $ids[$id] = true;
        }
        foreach ($xpath->query('//a[starts-with(@href, "#")]') as $link) {
            $target = substr($link->getAttribute('href'), 1);
            expect(isset($ids[$target]), "{$path}: link to missing #{$target}");
        }
        expect($xpath->query('//h1')->length === 1, "{$path}: expected exactly one h1");
        expect($xpath->query('//*[@style]')->length === 0, "{$path}: inline style attribute (blocked by the CSP)");
        foreach ($xpath->query('//script') as $script) {
            $type = $script->getAttribute('type');
            expect($script->hasAttribute('src') || $type === 'application/ld+json', "{$path}: inline script (blocked by the CSP)");
        }
        foreach ($xpath->query('//img') as $img) {
            expect($img->hasAttribute('alt'), "{$path}: img without alt");
        }
        foreach ($xpath->query('//input[not(@type="hidden")] | //textarea') as $field) {
            $id = $field->getAttribute('id');
            expect($id !== '' && $xpath->query('//label[@for="' . $id . '"]')->length === 1, "{$path}: field {$id} has no label");
        }
    }
});

test('Under the hood renders in each language with real weights and the CSP', function (): void {
    foreach (['/under-the-hood/' => ['en', '/es/bajo-el-capo/'], '/es/bajo-el-capo/' => ['es', '/under-the-hood/']] as $path => [$lang, $other]) {
        $r = app()->handle('GET', $path);
        expect($r->status === 200, "$path renders");
        expect(str_contains($r->body, '<html lang="' . $lang . '"'), "$path is in its language");
        expect(str_contains($r->body, 'hreflang="' . ($lang === 'en' ? 'es' : 'en') . '" href="https://example.test' . $other . '"'), "$path points at its translation");
        expect(str_contains($r->body, 'js/hood.js'), "$path loads its readings script");
        expect(str_contains($r->body, 'class="hood__csp"><code>default-src') && str_contains($r->body, 'frame-ancestors'), "$path shows the CSP");
        expect((bool) preg_match('/<td class="num">[1-9][0-9]*\.[0-9] KB<\/td>/', $r->body), "$path shows measured weights");
    }
    expect(app()->handle('GET', '/under-the-hood')->status === 301, 'without the trailing slash it redirects');
    expect(app()->handle('POST', '/under-the-hood/')->status === 405, 'POST is refused');
    expect(!str_contains(app()->handle('GET', '/')->body, 'js/hood.js'), 'the home page does not load the readings script');
});

test('IndexNow: exactly one key file, and it holds its own name', function () use ($root): void {
    $keys = array_values(array_filter(glob($root . '/public/*.txt') ?: [], static fn (string $f): bool => (bool) preg_match('/\/[0-9a-f]{32}\.txt$/', $f)));
    expect(count($keys) === 1, 'one key file in public/');
    expect(count($keys) === 1 && trim((string) file_get_contents($keys[0])) === basename($keys[0], '.txt'), 'the file contains the key');
});

test('speculation rules: served as JSON and announced only on HTML pages', function (): void {
    $r = app()->handle('GET', '/speculationrules.json');
    expect($r->status === 200 && $r->header('Content-Type') === 'application/speculationrules+json', 'rules have their MIME type');
    $rules = json_decode($r->body, true);
    expect(is_array($rules) && ($rules['prerender'][0]['eagerness'] ?? '') === 'moderate', 'prerender on intent, not on load');
    expect(str_contains($r->body, "[href*='?']"), 'links with a query string (the contact image check) are excluded');
    expect(app()->handle('GET', '/')->header('Speculation-Rules') === '"/speculationrules.json"', 'home announces the rules');
    expect(app()->handle('GET', '/work/ai-platform/')->header('Speculation-Rules') === '"/speculationrules.json"', 'case page announces the rules');
    expect(app()->handle('GET', '/robots.txt')->header('Speculation-Rules') === null, 'plain text does not');
    expect(app()->handle('GET', '/nope')->header('Speculation-Rules') === null, 'a 404 does not');
});

test('llms.txt summarizes the profile for AI assistants', function (): void {
    $r = app()->handle('GET', '/llms.txt');
    expect($r->status === 200 && str_starts_with((string) $r->header('Content-Type'), 'text/markdown'), 'llms.txt is served as markdown');
    expect(str_starts_with($r->body, '# John Andrés Trujillo'), 'llms.txt starts with the name');
    expect(str_contains($r->body, '## Projects') && str_contains($r->body, 'Code on the Go'), 'llms.txt lists the projects');
    expect(str_contains($r->body, '## Notes') && str_contains($r->body, '/notes/code-on-the-go-ai-agent-on-the-phone/'), 'llms.txt lists the notes');
});

test('every asset a page references exists', function (): void {
    foreach (['/', '/es/', '/work/ai-platform/', '/work/code-on-the-go/', '/es/trabajo/ai-platform/'] as $path) {
        $html = app()->handle('GET', $path)->body;
        expect(!str_contains($html, '?v=missing'), "{$path}: references an asset that is not in public/assets");
    }
});

test('HTML: heading levels never skip', function (): void {
    foreach (['/', '/es/', '/work/ai-platform/', '/es/trabajo/code-on-the-go/', '/under-the-hood/', '/es/bajo-el-capo/', '/notes/', '/notes/code-on-the-go-ai-agent-on-the-phone/'] as $path) {
        $doc = dom(app()->handle('GET', $path)->body);
        $previous = 0;
        foreach ((new DOMXPath($doc))->query('//h1|//h2|//h3|//h4|//h5|//h6') as $heading) {
            $level = (int) substr($heading->nodeName, 1);
            expect($level <= $previous + 1, "{$path}: h{$previous} is followed by h{$level} (\"" . trim($heading->textContent) . '")');
            $previous = $level;
        }
    }
});

test('JSON-LD parses and names no employer', function (): void {
    $html = app()->handle('GET', '/')->body;
    expect(preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m) === 1, 'JSON-LD block missing');
    $data = json_decode($m[1], true, 32, JSON_THROW_ON_ERROR);
    expect($data['mainEntity']['@type'] === 'Person', 'JSON-LD describes a Person');
    expect(!isset($data['mainEntity']['worksFor']) && !isset($data['mainEntity']['alumniOf']), 'JSON-LD must not name organizations');
});

test('every pin links to its evidence list', function (): void {
    $doc = dom(app()->handle('GET', '/')->body);
    $xpath = new DOMXPath($doc);
    $pins = $xpath->query('//a[contains(@class, "pin__link")]');
    expect($pins->length === 14, 'expected 14 pins, found ' . $pins->length);
    foreach ($pins as $pin) {
        $target = substr($pin->getAttribute('href'), 1);
        $details = $doc->getElementById($target);
        expect($details !== null && $details->nodeName === 'details', "pin {$target} has no evidence list");
        expect((int) $pin->getAttribute('data-count') > 0, "pin {$target} has a zero count");
    }
});

test('home: cross-project recommendations show LinkedIn photos and a monogram fallback', function (): void {
    foreach (['/' => ["What people I've worked with say", 'View on LinkedIn'], '/es/' => ['Lo que dicen quienes han trabajado conmigo', 'Ver en LinkedIn']] as $path => [$title, $via]) {
        $html = app()->handle('GET', $path)->body;
        expect(str_contains($html, 'id="recommendations"'), "{$path}: recommendations section missing");
        expect(str_contains($html, htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8')), "{$path}: section title missing");
        expect(str_contains($html, '>' . $via . '</a>'), "{$path}: via-LinkedIn label missing");
        foreach (['Adan Argueta', 'David Schachter', 'Akash Yadav', 'Oluwadara Abijo', 'Avesta Narimani', 'Joel Menchavez'] as $name) {
            expect(str_contains($html, $name), "{$path}: missing {$name}");
        }
        expect(str_contains($html, 'John did great work and it will make the world better.'), "{$path}: David's quote missing");
        expect(strpos($html, 'id="work"') < strpos($html, 'id="recommendations"') && strpos($html, 'id="recommendations"') < strpos($html, 'id="experience"'), "{$path}: recommendations must follow work");

        $xpath = new DOMXPath(dom($html));
        $avatars = $xpath->query('//*[@id="recommendations"]//a[contains(@class, "rec__avatar")]');
        expect($avatars->length === 6, "{$path}: expected six profile links, found " . $avatars->length);
        $photos = $xpath->query('//*[@id="recommendations"]//a[contains(@class, "rec__avatar")]/img');
        expect($photos->length === 5, "{$path}: expected five public photos and one monogram fallback");
        foreach ($photos as $photo) {
            expect($photo->getAttribute('alt') === '', "{$path}: avatar photos must be decorative beside the visible name");
        }
        expect(str_contains($html, '>AY</span>'), "{$path}: Akash's monogram fallback missing");
    }
});

// ---------- Contact form ----------

/** A POST that passes every check unless a test overrides a field. */
function post(array $fields = [], ?App $app = null, string $ip = '203.0.113.7'): Response
{
    $app ??= app();
    $contact = new Contact($app->config());
    $token = $contact->token(time() - 10);
    $phrase = 'q' . bin2hex(random_bytes(3));           // a fresh challenge per post: tokens are single-use
    $challenge = $contact->captcha()?->issueFor($phrase, time() - 10);

    return $app->handle('POST', '/contact', $fields + [
        'lang' => 'en',
        'token' => $token,
        'captcha_token' => $challenge['token'] ?? '',
        'captcha_answer' => strtoupper($phrase),
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.test',
        'org' => '',
        'message' => 'Hello, I would like to talk about a senior role on our team.',
        'website' => '',
    ], ['REMOTE_ADDR' => $ip]);
}

function mailLog(App $app): array
{
    $file = $app->config()['var_dir'] . '/mail.log';

    return is_file($file) ? array_filter(explode("\n", (string) file_get_contents($file))) : [];
}

test('contact: a valid message is logged and redirects back', function (): void {
    $app = app();
    $before = count(mailLog($app));
    $r = post([], $app, '203.0.113.10');
    expect($r->status === 303 && $r->header('Location') === '/?sent=1#contact', 'expected 303 to /?sent=1#contact, got ' . $r->status);
    expect(count(mailLog($app)) === $before + 1, 'message was not delivered to the log');
    $es = post(['lang' => 'es'], $app, '203.0.113.11');
    expect($es->header('Location') === '/es/?sent=1#contact', 'Spanish form returns to /es/');
    $page = $app->handle('GET', '/?sent=1');
    expect(str_contains($page->body, 'notice--ok'), 'the sent page shows the confirmation');
});

test('contact: honeypot is accepted silently and sends nothing', function (): void {
    $app = app();
    $before = count(mailLog($app));
    $r = post(['website' => 'https://spam.example'], $app, '203.0.113.12');
    expect($r->status === 303, 'honeypot should look like success');
    expect(count(mailLog($app)) === $before, 'honeypot submission must not be delivered');
});

test('contact: validation errors keep the values and point at the fields', function (): void {
    $r = post(['name' => '', 'email' => 'not-an-email', 'message' => 'short'], null, '203.0.113.13');
    expect($r->status === 422, 'expected 422, got ' . $r->status);
    expect(str_contains($r->body, 'aria-invalid="true" aria-describedby="error-email"'), 'email field not marked invalid');
    expect(str_contains($r->body, 'id="error-message"'), 'message error not shown');
    expect(str_contains($r->body, 'value="not-an-email"'), 'entered values must be kept');
    expect($r->header('Cache-Control') === 'no-store', 'error pages are not cacheable');
});

test('contact: too fast, forged or expired tokens are refused', function (): void {
    $app = app();
    $contact = new Contact($app->config());
    expect(post(['token' => $contact->token()], $app)->status === 422, 'a token from this second is too fast');
    expect(post(['token' => (time() - 10) . '.' . str_repeat('0', 32)], $app)->status === 422, 'forged signature accepted');
    expect(post(['token' => $contact->token(time() - Contact::MAX_AGE - 5)], $app)->status === 422, 'expired token accepted');
    expect(post(['token' => ''], $app)->status === 422, 'missing token accepted');
});

test('contact: header injection is neutralized', function (): void {
    $app = app();
    $r = post(['name' => "Eve\r\nBcc: victim@example.test", 'email' => "eve@example.test\r\nBcc: x@example.test"], $app, '203.0.113.14');
    expect($r->status === 422, 'an email address with a line break must be rejected');
    $r = post(['name' => "Eve\r\nBcc: victim@example.test"], $app, '203.0.113.15');
    expect($r->status === 303, 'a name with a line break is cleaned, not rejected');
    $log = mailLog($app);
    $last = json_decode((string) end($log), true);
    expect(!str_contains($last['body'], "\nBcc:"), 'line break survived into the message header block');
});

test('contact: hourly limit per connection', function (): void {
    $app = app();
    $ip = '198.51.100.' . random_int(1, 254);
    for ($i = 0; $i < Contact::MAX_PER_HOUR; $i++) {
        expect(post([], $app, $ip)->status === 303, 'message ' . ($i + 1) . ' should pass');
    }
    $r = post([], $app, $ip);
    expect($r->status === 429 && $r->header('Retry-After') === '3600', 'the next message should be limited');
});

test('contact: disabled form says so and never pretends to send', function (): void {
    $app = app(['mail_mode' => 'off']);
    expect(str_contains($app->handle('GET', '/')->body, 'The form is offline right now'), 'disabled form should explain itself');
    expect(post([], $app)->status === 503, 'posting to a disabled form should be 503');
});

test('captcha: right answer once, then never again', function (): void {
    expect(Captcha::available(), 'GD with FreeType is needed for these tests');
    $captcha = new Captcha('secret', sys_get_temp_dir() . '/portfolio-captcha-' . bin2hex(random_bytes(3)));
    $challenge = $captcha->issueFor('ab0l5', time() - 10);
    expect(str_starts_with($challenge['image'], 'data:image/png;base64,'), 'image is an inline PNG');
    expect(!str_contains(base64_decode(strtr(explode('.', $challenge['token'])[0], '-_', '+/')), 'ab0l5'), 'the token must not carry the answer');
    expect(!$captcha->verify($challenge['token'], 'wrong'), 'wrong answer accepted');
    expect($captcha->verify($challenge['token'], ' ABOL5 '), 'case and 0/O, 1/l folding should be forgiven');
    expect(!$captcha->verify($challenge['token'], 'ab0l5'), 'a solved token must not be reusable');
    $fast = $captcha->issueFor('xyz12');
    expect(!$captcha->verify($fast['token'], 'xyz12'), 'answered within MIN_SECONDS');
    $old = $captcha->issueFor('xyz12', time() - Captcha::TTL - 5);
    expect(!$captcha->verify($old['token'], 'xyz12'), 'expired token accepted');
    $forged = explode('.', $captcha->issueFor('xyz12', time() - 10)['token'])[0] . '.' . str_repeat('0', 64);
    expect(!$captcha->verify($forged, 'xyz12'), 'forged signature accepted');
    expect(!(new Captcha('other', sys_get_temp_dir()))->verify($challenge['token'], 'ab0l5'), 'token signed with another secret accepted');
});

test('contact: the image check is required', function (): void {
    $r = post(['captcha_answer' => 'nope'], null, '203.0.113.40');
    expect($r->status === 422 && str_contains($r->body, 'id="error-captcha"'), 'a wrong answer must be refused with a field error');
    expect(str_contains($r->body, 'data:image/png;base64,'), 'the error page shows a new image right away');
    expect(post(['captcha_token' => ''], null, '203.0.113.41')->status === 422, 'a missing token must be refused');
});

test('captcha: cached page loads it lazily, ?challenge=1 renders it inline', function (): void {
    $page = app()->handle('GET', '/');
    expect(!str_contains($page->body, 'data:image/png'), 'the cacheable page must not embed a challenge');
    expect(str_contains($page->body, 'href="?challenge=1#contact"'), 'no-JS link to load the check');
    $with = app()->handle('GET', '/es/?challenge=1');
    expect(str_contains($with->body, 'data:image/png;base64,') && $with->header('Cache-Control') === 'no-store', 'inline challenge, never cached');
    $json = app()->handle('GET', '/contact/challenge');
    $data = json_decode($json->body, true);
    expect($json->status === 200 && str_starts_with($data['image'] ?? '', 'data:image/png') && ($data['token'] ?? '') !== '', 'challenge endpoint returns image and token');
    expect(app(['mail_mode' => 'off'])->handle('GET', '/contact/challenge')->status === 404, 'no challenge when the form is off');
});

test('metrics: off by default, nothing leaves the page', function (): void {
    $app = app(['metrics_mode' => 'off']);
    expect(!str_contains($app->handle('GET', '/')->body, 'data-metrics'), 'metrics flag must be absent');
    expect($app->handle('POST', '/e', [], ['HTTP_USER_AGENT' => 'Mozilla/5.0'], '{"event":"$pageview"}')->status === 204, 'beacon answers 204');
    expect($app->metrics()->pending() === [], 'nothing queued when off');
});

test('metrics: allow-list, privacy and limits', function (): void {
    $dir = sys_get_temp_dir() . '/portfolio-metrics-' . bin2hex(random_bytes(3));
    $app = app(['metrics_mode' => 'log', 'var_dir' => $dir]);
    $server = ['REMOTE_ADDR' => '198.51.100.9', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh)'];
    expect(str_contains($app->handle('GET', '/')->body, 'data-metrics="on"'), 'page flags metrics on');
    $ok = $app->handle('POST', '/e', [], $server, json_encode(['event' => '$pageview', 'props' => ['$pathname' => '/', 'lang' => 'en', 'email' => 'x@y.z']]));
    expect($ok->status === 204, 'valid event accepted');
    $event = $app->metrics()->pending()[0] ?? [];
    expect(($event['event'] ?? '') === '$pageview' && !isset($event['properties']['email']), 'unknown properties are dropped');
    expect($event['properties']['$process_person_profile'] === false && $event['properties']['$geoip_disable'] === true, 'no profiles, no GeoIP');
    expect(!str_contains(json_encode($event), '198.51.100.9'), 'the IP address must never be sent');
    expect(($event['properties']['$raw_user_agent'] ?? '') === 'Mozilla/5.0 (Macintosh)', 'user-agent is sent for device/browser/OS');
    expect(($event['properties']['$os'] ?? '') === 'Mac OS X' && ($event['properties']['$device_type'] ?? '') === 'Desktop', 'device and OS are read from the user-agent');
    $phone = Portfolio\Metrics::device('Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36 [FBAN/EMA;FBAV/400.0]');
    expect($phone === ['$browser' => 'Facebook in-app', '$os' => 'Android', '$device_type' => 'Mobile'], 'a phone in the Facebook app is recognised');
    expect(Portfolio\Metrics::device('Mozilla/5.0 (iPad; CPU OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Version/17.0 Mobile/15E148 Safari/604.1')['$device_type'] === 'Tablet', 'an iPad is a tablet');
    $geoApp = app(['metrics_mode' => 'log', 'var_dir' => $dir . '-geo']);
    $geoApp->handle('POST', '/e', [], $server, json_encode(['event' => '$pageview', 'props' => ['$pathname' => '/', 'tz' => 'America/Guayaquil', 'blang' => 'es-EC']]));
    $geo = array_values(array_slice($geoApp->metrics()->pending(), -1))[0]['properties'] ?? [];
    expect(($geo['tz'] ?? '') === 'America/Guayaquil' && ($geo['blang'] ?? '') === 'es-EC', 'time zone and browser language are kept');
    $geoApp->handle('POST', '/e', [], $server, json_encode(['event' => '$pageview', 'props' => ['$pathname' => '/', 'tz' => '<script>', 'blang' => 'x@y.z']]));
    $bad = array_values(array_slice($geoApp->metrics()->pending(), -1))[0]['properties'] ?? [];
    expect(!isset($bad['tz']) && !isset($bad['blang']), 'a time zone or language that is not one is dropped');
    expect(str_starts_with($event['distinct_id'], 'anon-'), 'anonymous visitor id');
    expect(!isset($event['properties']['internal']), 'visitors are not marked internal');
    $owner = app(['metrics_mode' => 'log', 'var_dir' => $dir]);
    $owner->handle('POST', '/e', [], $server, '{"event":"pin_selected","props":{"pin":"llm","internal":1}}');
    $owner->handle('POST', '/e', [], $server, '{"event":"pin_selected","props":{"pin":"llm","internal":"yes"}}');
    $owner->handle('POST', '/e', [], $server, '{"event":"$pageview","props":{"$pathname":"/","utm_source":"linkedin","utm_medium":"profile"}}');
    [$own, $other, $tagged] = $owner->metrics()->pending() + [[], [], []];
    expect(($tagged['properties']['utm_source'] ?? '') === 'linkedin' && ($tagged['properties']['utm_medium'] ?? '') === 'profile', 'a pageview keeps its UTM tags');
    expect(($own['properties']['internal'] ?? null) === true, 'the owner\'s browser is marked internal');
    expect(!isset($other['properties']['internal']), 'only internal=1 marks a visit');
    expect($app->handle('POST', '/e', [], $server, '{"event":"buy_now"}')->status === 400, 'unknown event refused');
    expect($app->handle('POST', '/e', [], $server, str_repeat('x', 5000))->status === 413, 'oversized body refused');
    $bots = count($app->metrics()->pending());
    $app->handle('POST', '/e', [], ['HTTP_USER_AGENT' => 'Googlebot/2.1'] + $server, '{"event":"$pageview"}');
    expect(count($app->metrics()->pending()) === $bots, 'bots are not recorded');
    $app->finish();
    $lines = file($dir . '/events.log');
    expect(count($lines) === 1 && json_decode($lines[0], true)['event'] === '$pageview', 'flush writes the queued event');
    post([], $app, '203.0.113.50');
    expect((array_column($app->metrics()->pending(), 'event')[0] ?? '') === 'contact_submitted', 'contact outcome is recorded server-side');
    $limited = app(['metrics_mode' => 'log', 'var_dir' => $dir]);
    $statuses = [];
    for ($i = 0; $i < 301; $i++) {
        $statuses[] = $limited->handle('POST', '/e', [], ['REMOTE_ADDR' => '198.51.100.77'] + $server, '{"event":"pin_selected","props":{"pin":"llm"}}')->status;
    }
    expect(end($statuses) === 429, 'hourly limit per connection');
});

// ---------- Done ----------

$total = $passed + $failed;
fwrite(STDOUT, "\n{$passed}/{$total} passed\n");
exit($failed > 0 ? 1 : 0);
