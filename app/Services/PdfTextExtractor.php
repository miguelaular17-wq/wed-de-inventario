<?php

namespace App\Services;

use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Extrae texto de un PDF. Smalot falla con algunos estados Bancaribe (XForm);
 * si queda vacío se prueba pdftotext y luego Python (pypdf / pymupdf).
 */
class PdfTextExtractor
{
    public function texto(string $path): string
    {
        $texto = $this->viaSmalot($path);
        if ($this->tieneTextoUtil($texto)) {
            return $texto;
        }

        $texto = $this->viaPdftotext($path);
        if ($this->tieneTextoUtil($texto)) {
            return $texto;
        }

        $texto = $this->viaPython($path);
        if ($this->tieneTextoUtil($texto)) {
            return $texto;
        }

        return trim($texto);
    }

    private function viaSmalot(string $path): string
    {
        try {
            return (string) (new Parser)->parseFile($path)->getText();
        } catch (Throwable) {
            return '';
        }
    }

    private function viaPdftotext(string $path): string
    {
        $bin = $this->comandoDisponible('pdftotext');
        if ($bin === null) {
            return '';
        }

        $out = tempnam(sys_get_temp_dir(), 'pdfxt');
        if ($out === false) {
            return '';
        }
        try {
            $cmd = escapeshellarg($bin).' -layout '.escapeshellarg($path).' '.escapeshellarg($out).' 2>'.(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
            exec($cmd, $_, $code);
            if ($code !== 0 || ! is_file($out)) {
                return '';
            }

            return (string) file_get_contents($out);
        } finally {
            @unlink($out);
        }
    }

    private function viaPython(string $path): string
    {
        $py = $this->comandoDisponible('python')
            ?? $this->comandoDisponible('python3')
            ?? $this->comandoDisponible('py');
        if ($py === null) {
            return '';
        }

        $script = <<<'PY'
import sys
path = sys.argv[1]
text = ''
try:
    from pypdf import PdfReader
    r = PdfReader(path)
    text = '\n'.join((p.extract_text() or '') for p in r.pages)
except Exception:
    text = ''
if len(text.strip()) < 40:
    try:
        import pymupdf
        doc = pymupdf.open(path)
        text = '\n'.join(page.get_text() for page in doc)
    except Exception:
        try:
            import fitz
            doc = fitz.open(path)
            text = '\n'.join(page.get_text() for page in doc)
        except Exception:
            pass
sys.stdout.buffer.write(text.encode('utf-8', errors='replace'))
PY;

        $tmp = tempnam(sys_get_temp_dir(), 'pdfpy');
        if ($tmp === false) {
            return '';
        }
        $scriptFile = $tmp.'.py';
        @unlink($tmp);
        file_put_contents($scriptFile, $script);
        try {
            $cmd = escapeshellarg($py).' '.escapeshellarg($scriptFile).' '.escapeshellarg($path).' 2>'.(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
            $out = [];
            exec($cmd, $out, $code);
            if ($code !== 0) {
                return '';
            }

            return implode("\n", $out);
        } finally {
            @unlink($scriptFile);
        }
    }

    private function tieneTextoUtil(string $texto): bool
    {
        $t = trim($texto);

        return strlen($t) >= 40 && preg_match('/\d/', $t) === 1;
    }

    private function comandoDisponible(string $bin): ?string
    {
        $cmd = PHP_OS_FAMILY === 'Windows'
            ? 'where '.escapeshellarg($bin)
            : 'command -v '.escapeshellarg($bin);
        $out = [];
        exec($cmd.' 2>'.(PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'), $out, $code);
        if ($code !== 0 || $out === []) {
            return null;
        }
        $first = trim((string) $out[0]);

        return $first !== '' ? $first : null;
    }
}
