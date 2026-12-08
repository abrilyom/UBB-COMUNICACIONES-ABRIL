<?php
// Pestañas de la sección "Revisión": Revisión manual (servicios que no se
// pueden cortar ni reactivar solos) y Revisión UISP (pagos de UISP con dudas).
// Las usan revision_grezz.php y revision_uisp.php; el menú lateral tiene una
// sola opción, "Revisión".
$paginaRevision = basename($_SERVER["PHP_SELF"] ?? "");
$pestanasRevision = [
    "revision_grezz.php" => "Revisión manual",
    "revision_uisp.php" => "Revisión UISP",
];
?>
<nav class="hist-pestanas" aria-label="Tipo de revisión">
    <?php foreach ($pestanasRevision as $archivoRevision => $textoRevision): ?>
        <a href="<?= $archivoRevision ?>"<?= $paginaRevision === $archivoRevision ? ' aria-current="page"' : "" ?>><?= $textoRevision ?></a>
    <?php endforeach; ?>
</nav>
