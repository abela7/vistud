<?php

namespace App\Study;

use ZipArchive;

/**
 * The files a student can upload, and the check that a file really is what
 * its name says (docs/specs/workspaces.md step 4). The bytes decide, not the
 * name or the browser: a program renamed to .pdf, an Office file with macros
 * or a PDF with scripts is refused. Nothing here opens or runs a file; later
 * readers (search, the AI connections) get only files that passed, and must
 * still treat their contents as untrusted data.
 */
final class FileTypes
{
    /** extension => [kind, MIME type served, label] */
    public const TYPES = [
        'pdf' => ['pdf', 'application/pdf', 'PDF'],
        'docx' => ['document', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'Word document'],
        'doc' => ['document', 'application/msword', 'Word document'],
        'odt' => ['document', 'application/vnd.oasis.opendocument.text', 'Document'],
        'pptx' => ['slides', 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'PowerPoint'],
        'ppt' => ['slides', 'application/vnd.ms-powerpoint', 'PowerPoint'],
        'odp' => ['slides', 'application/vnd.oasis.opendocument.presentation', 'Presentation'],
        'xlsx' => ['spreadsheet', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Excel'],
        'xls' => ['spreadsheet', 'application/vnd.ms-excel', 'Excel'],
        'ods' => ['spreadsheet', 'application/vnd.oasis.opendocument.spreadsheet', 'Spreadsheet'],
        // A book (the owner's ask, 2026-12-08): downloaded to read, and its chapters read as text; never shown or run.
        'epub' => ['book', 'application/epub+zip', 'EPUB book'],
        'txt' => ['text', 'text/plain', 'Text'],
        'md' => ['text', 'text/markdown', 'Markdown'],
        'csv' => ['text', 'text/csv', 'CSV'],
        // Code and config (the owner's ask, 2026-10-25: a lab's .java): plain UTF-8 text, always served as text/plain,
        // so a script is only ever shown as its source, never run. A web page stays refused.
        'java' => ['text', 'text/plain', 'Java'],
        'sql' => ['text', 'text/plain', 'SQL'],
        'py' => ['text', 'text/plain', 'Python'],
        'ipynb' => ['text', 'text/plain', 'Jupyter notebook'],
        'js' => ['text', 'text/plain', 'JavaScript'],
        'ts' => ['text', 'text/plain', 'TypeScript'],
        'jsx' => ['text', 'text/plain', 'JavaScript'],
        'tsx' => ['text', 'text/plain', 'TypeScript'],
        'c' => ['text', 'text/plain', 'C'],
        'h' => ['text', 'text/plain', 'C header'],
        'cpp' => ['text', 'text/plain', 'C++'],
        'hpp' => ['text', 'text/plain', 'C++ header'],
        'cs' => ['text', 'text/plain', 'C#'],
        'kt' => ['text', 'text/plain', 'Kotlin'],
        'swift' => ['text', 'text/plain', 'Swift'],
        'go' => ['text', 'text/plain', 'Go'],
        'rs' => ['text', 'text/plain', 'Rust'],
        'rb' => ['text', 'text/plain', 'Ruby'],
        'php' => ['text', 'text/plain', 'PHP'],
        'dart' => ['text', 'text/plain', 'Dart'],
        'r' => ['text', 'text/plain', 'R'],
        'm' => ['text', 'text/plain', 'MATLAB'],
        'css' => ['text', 'text/plain', 'CSS'],
        'json' => ['text', 'text/plain', 'JSON'],
        'xml' => ['text', 'text/plain', 'XML'],
        'yml' => ['text', 'text/plain', 'YAML'],
        'yaml' => ['text', 'text/plain', 'YAML'],
        'sh' => ['text', 'text/plain', 'Shell script'],
        'properties' => ['text', 'text/plain', 'Properties'],
        'ini' => ['text', 'text/plain', 'Settings'],
        'log' => ['text', 'text/plain', 'Log'],
        'tex' => ['text', 'text/plain', 'LaTeX'],
        'png' => ['image', 'image/png', 'Image'],
        'jpg' => ['image', 'image/jpeg', 'Image'],
        'gif' => ['image', 'image/gif', 'Image'],
        'webp' => ['image', 'image/webp', 'Image'],
    ];

    /** Office Open XML: the part every real file of the type has. */
    private const OOXML_MAIN = ['docx' => 'word/document.xml', 'pptx' => 'ppt/presentation.xml', 'xlsx' => 'xl/workbook.xml'];

    /** For the upload dialog: what can be uploaded. */
    public static function accept(): string
    {
        return implode(',', array_map(fn ($ext) => ".{$ext}", [...array_keys(self::TYPES), 'jpeg']));
    }

    /** The extension a name ends in, lower-case, with .jpeg as .jpg. */
    public static function extension(string $name): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return $extension === 'jpeg' ? 'jpg' : $extension;
    }

    /**
     * Checks the file at $path is a real, safe $extension file. Returns
     * [kind, MIME type, label], or refuses with a 422 on the `file` field.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function inspect(string $path, string $extension): array
    {
        $type = self::TYPES[$extension] ?? null;
        if ($type === null) {
            Input::refuse(['file' => 'This kind of file can\'t be uploaded. Use PDF, Word, PowerPoint, Excel, OpenDocument, text or code (like .java, .sql, .py), an EPUB book, or an image (PNG, JPG, GIF, WebP). Zip files are not taken.']);
        }

        // Word, PowerPoint, Excel and OpenDocument files are ZIP files inside: without PHP's zip extension they
        // can't be checked, which is this server's problem, not the file's (php artisan vistud:doctor says so).
        // A picture is taken for what it really is: one saved as .jpg is often really WebP or PNG (from a phone, a
        // chat or the web), and the browser shows it once it is served as that.
        if ($type[0] === 'image') {
            return ['image', self::imageMime($path), $type[2]];
        }

        if (in_array($extension, ['docx', 'pptx', 'xlsx', 'odt', 'odp', 'ods', 'epub'], true) && ! class_exists(ZipArchive::class)) {
            Input::refuse(['file' => 'This computer can\'t check '.$type[2].' files yet: PHP\'s zip extension is off. Run php artisan vistud:doctor to see how to turn it on.']);
        }

        $problem = match ($extension) {
            'pdf' => self::pdf($path),
            'docx', 'pptx', 'xlsx' => self::ooxml($path, self::OOXML_MAIN[$extension]),
            'odt', 'odp', 'ods' => self::odf($path, $type[1]),
            'epub' => self::epub($path),
            'doc', 'ppt', 'xls' => self::ole($path),
            default => self::text($path),
        };
        if ($problem !== null) {
            Input::refuse(['file' => $problem]);
        }

        return $type;
    }

    private static function pdf(string $path): ?string
    {
        $bytes = (string) file_get_contents($path);
        if (! str_contains(substr($bytes, 0, 1024), '%PDF-')) {
            return 'This file isn\'t really a PDF.';
        }
        // Scripts and launch actions: a PDF that runs things isn't taken.
        // Best effort (compressed object streams can hide them); nothing
        // here ever opens a PDF, and browsers show it in their own sandbox.
        if (preg_match('#/(JavaScript|JS|Launch)[\s/<(\[]#', $bytes) === 1) {
            return 'This PDF contains scripts, which ViStud doesn\'t accept. Print it to a new PDF and upload that.';
        }

        return null;
    }

    private static function ooxml(string $path, string $mainPart): ?string
    {
        $names = self::zipEntries($path);
        if ($names === null) {
            return 'This file isn\'t really a '.self::label($mainPart).'.';
        }
        if (! in_array('[Content_Types].xml', $names, true) || ! in_array($mainPart, $names, true)) {
            return 'This file isn\'t really a '.self::label($mainPart).'.';
        }
        foreach ($names as $name) {
            if (str_ends_with(strtolower($name), 'vbaproject.bin') || str_contains(strtolower($name), '/activex/')) {
                return 'This file contains macros, which ViStud doesn\'t accept. Save it without macros (as .docx, .pptx or .xlsx) and upload that.';
            }
        }

        return null;
    }

    /** A real EPUB: a zip whose first entry, stored uncompressed, says application/epub+zip, with its book index. */
    private static function epub(string $path): ?string
    {
        $mime = 'application/epub+zip';
        $names = self::zipEntries($path);
        $head = (string) file_get_contents($path, length: 30 + 8 + strlen($mime));
        if ($names === null || substr($head, 30, 8) !== 'mimetype' || substr($head, 38) !== $mime || ! in_array('META-INF/container.xml', $names, true)) {
            return 'This file is not really an EPUB book.';
        }

        return null;
    }

    private static function odf(string $path, string $mime): ?string
    {
        $names = self::zipEntries($path);
        // The first entry is `mimetype`, stored uncompressed, holding the type.
        $head = (string) file_get_contents($path, length: 30 + 8 + strlen($mime));
        if ($names === null || substr($head, 30, 8) !== 'mimetype' || substr($head, 38) !== $mime || ! in_array('content.xml', $names, true)) {
            return 'This file isn\'t really an OpenDocument file of that kind.';
        }
        foreach ($names as $name) {
            if (str_starts_with($name, 'Basic/') || str_starts_with($name, 'Scripts/')) {
                return 'This file contains macros, which ViStud doesn\'t accept. Save it without macros and upload that.';
            }
        }

        return null;
    }

    /** The older Office formats (.doc, .ppt, .xls): a compound file, without macro storage. */
    private static function ole(string $path): ?string
    {
        $bytes = (string) file_get_contents($path);
        if (! str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return 'This file isn\'t really an Office file of that kind.';
        }
        $utf16 = fn (string $name) => implode("\0", str_split($name))."\0";
        if (str_contains($bytes, $utf16('_VBA_PROJECT')) || str_contains($bytes, $utf16('Macros'))) {
            return 'This file contains macros, which ViStud doesn\'t accept. Save it without macros (as .docx, .pptx or .xlsx) and upload that.';
        }

        return null;
    }

    private static function text(string $path): ?string
    {
        $bytes = (string) file_get_contents($path);

        return str_contains($bytes, "\0") || ! mb_check_encoding($bytes, 'UTF-8')
            ? 'This isn\'t a plain text file. Text files must be UTF-8.'
            : null;
    }

    /** What kind of picture the file really is (PNG, JPEG, GIF or WebP), or a refusal that says why not. */
    private static function imageMime(string $path): string
    {
        $info = @getimagesize($path);
        $mime = is_array($info) ? ($info['mime'] ?? null) : null;
        if (in_array($mime, ['image/png', 'image/jpeg', 'image/gif', 'image/webp'], true)) {
            return $mime;
        }
        // An iPhone photo: HEIC inside, whatever its name. Browsers can't show it.
        $head = (string) file_get_contents($path, length: 12);
        if (substr($head, 4, 4) === 'ftyp' && in_array(substr($head, 8, 4), ['heic', 'heix', 'hevc', 'heim', 'heis', 'mif1', 'msf1'], true)) {
            Input::refuse(['file' => 'This photo is in Apple\'s HEIC format, which browsers can\'t show. Save it as JPG first (on an iPhone: Settings, Camera, Formats, Most Compatible), then upload it.']);
        }
        Input::refuse(['file' => 'This file isn\'t really a picture. Use PNG, JPG, GIF or WebP.']);

        return '';
    }

    /** The names inside a ZIP file, or null when it isn't one (or this server can't read ZIP files). */
    private static function zipEntries(string $path): ?array
    {
        if (! class_exists(ZipArchive::class) || ! str_starts_with((string) file_get_contents($path, length: 4), "PK\x03\x04")) {
            return null;
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return null;
        }
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();

        return $names;
    }

    private static function label(string $mainPart): string
    {
        return ['word/document.xml' => 'Word document', 'ppt/presentation.xml' => 'PowerPoint file', 'xl/workbook.xml' => 'Excel file'][$mainPart];
    }
}
