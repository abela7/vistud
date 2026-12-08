<?php

namespace Tests\Feature\Study;

use App\Platform\Errors\Unprocessable;
use App\Study\Files;
use App\Study\FileTexts;
use App\Study\Workspaces;
use Tests\Concerns\CreatesAccounts;
use Tests\Concerns\MakesStudyFiles;
use Tests\Concerns\RefreshesDatabase;
use Tests\TestCase;
use ZipArchive;

/**
 * An EPUB book uploads (the owner's ask, 2026-12-08): checked to really be one, offered as a download, and its chapters
 * read as text in reading order, scripts left out. A zip that only says .epub is not taken.
 */
class EpubFilesTest extends TestCase
{
    use CreatesAccounts, MakesStudyFiles, RefreshesDatabase;

    /** A small book: two chapters, listed in the spine in the other order than in the zip. */
    private function book(bool $marked = true): string
    {
        $path = tempnam(sys_get_temp_dir(), 'vistud-epub-');
        @unlink($path);
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        if ($marked) {
            $zip->addFromString('mimetype', 'application/epub+zip');
            $zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
        }
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0"?><container xmlns="urn:oasis:names:tc:opendocument:xmlns:container" version="1.0"><rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0"?><package xmlns="http://www.idpf.org/2007/opf" version="3.0"><metadata xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Database Systems</dc:title><dc:creator>Glyn Hughes</dc:creator></metadata>'
            .'<manifest><item id="c2" href="Text/two.xhtml" media-type="application/xhtml+xml"/><item id="c1" href="Text/one.xhtml" media-type="application/xhtml+xml"/></manifest><spine><itemref idref="c1"/><itemref idref="c2"/></spine></package>');
        $zip->addFromString('OEBPS/Text/two.xhtml', '<html xmlns="http://www.w3.org/1999/xhtml"><body><h1>Joins</h1><p>A left join keeps every left row.</p></body></html>');
        $zip->addFromString('OEBPS/Text/one.xhtml', '<html xmlns="http://www.w3.org/1999/xhtml"><head><style>p{}</style></head><body><h1>Normalisation</h1><p>Third normal form &amp; keys.</p><script>alert(1)</script></body></html>');
        $zip->close();
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    public function test_an_epub_uploads_as_a_book_its_chapters_are_read_in_order_and_a_fake_is_refused(): void
    {
        $user = $this->student();
        $by = $this->principal($user);
        $course = app(Workspaces::class)->create($by, ['name' => 'Database Systems'])->id;
        $files = app(Files::class);

        $book = $files->upload($by, 'workspace', $course, $this->book(), 'Database Systems.epub');
        $this->assertSame(['book', 'EPUB book', 'book-open'], [$book->kind, $book->typeLabel(), $book->icon()]);
        $this->actingAs($user)->get(route('files.content', [$book->id, 'download' => 1]))->assertOk()->assertHeader('Content-Type', 'application/epub+zip');
        $this->get(route('workspaces.files.show', [$course, $book->id]))->assertOk()->assertSee('No preview for EPUB book files yet')->assertSee('Calibre');

        $read = app(FileTexts::class)->of($by, $book->id);
        $text = implode("\n", $read->pages);
        $this->assertLessThan(strpos($text, 'Joins'), strpos($text, 'Normalisation'));
        $this->assertStringContainsString('Third normal form & keys.', $text);
        $this->assertStringNotContainsString('alert', $text);
        $this->assertSame(['Database Systems', 'Glyn Hughes', 2], [$read->facts['title'], $read->facts['author'], $read->facts['chapters']]);

        foreach (['No marker.epub' => $this->book(false), 'Just text.epub' => $this->temp('not a book')] as $name => $path) {
            try {
                $files->upload($by, 'workspace', $course, $path, $name);
                $this->fail("{$name} was taken.");
            } catch (Unprocessable $e) {
                $this->assertArrayHasKey('file', $e->details['fields']);
            }
        }
    }
}
