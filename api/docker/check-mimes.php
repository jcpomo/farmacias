<?php

declare(strict_types=1);

// Comprueba, dentro de la imagen, que finfo detecta por el contenido los ofimáticos que admite la API
// (config/gesfar/files.php). Si libmagic los viera como application/zip, la API los rechazaría.
// Uso: docker run --rm --entrypoint php <imagen> docker/check-mimes.php

$dir = sys_get_temp_dir().'/gesfar-mimes-'.bin2hex(random_bytes(4));
mkdir($dir);

/** @param array<string, string> $entries */
function makeZip(string $path, array $entries, bool $storeFirst = false): void
{
    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $first = true;
    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
        if ($first && $storeFirst) {
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }
        $first = false;
    }
    $zip->close();
}

$ooxmlTypes = '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"></Types>';
$rels = '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"></Relationships>';

$cases = [
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', ['[Content_Types].xml' => $ooxmlTypes, '_rels/.rels' => $rels, 'word/document.xml' => '<w:document/>'], false],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ['[Content_Types].xml' => $ooxmlTypes, '_rels/.rels' => $rels, 'xl/workbook.xml' => '<workbook/>'], false],
    'odt' => ['application/vnd.oasis.opendocument.text', ['mimetype' => 'application/vnd.oasis.opendocument.text', 'content.xml' => '<office:document-content/>'], true],
    'ods' => ['application/vnd.oasis.opendocument.spreadsheet', ['mimetype' => 'application/vnd.oasis.opendocument.spreadsheet', 'content.xml' => '<office:document-content/>'], true],
    // Un ZIP cualquiera no debe pasar por ofimático (la API lo rechaza).
    'zip' => ['application/zip', ['notas.txt' => 'hola'], false],
];

$finfo = new finfo(FILEINFO_MIME_TYPE);
$failed = 0;

foreach ($cases as $extension => [$expected, $entries, $storeFirst]) {
    $path = "{$dir}/muestra.{$extension}";
    makeZip($path, $entries, $storeFirst);
    $detected = (string) $finfo->file($path);
    $ok = $detected === $expected;
    $failed += $ok ? 0 : 1;
    printf("%s %s: %s%s\n", $ok ? 'OK ' : 'MAL', $extension, $detected, $ok ? '' : " (se esperaba {$expected})");
}

array_map('unlink', glob("{$dir}/*") ?: []);
rmdir($dir);

exit($failed === 0 ? 0 : 1);
