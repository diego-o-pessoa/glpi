<?php
error_reporting(0);
ob_clean();
// Guardado no navegador: sem isso o logo era baixado a cada pagina e o menu
// andava para o lado ate a imagem chegar.
header_remove('Pragma');
header_remove('Expires');
header('Cache-Control: public, max-age=604800');
header('Content-Type: image/png');
readfile(__DIR__ . '/../pics/ativa_logo.png');
