<?php

/**
 * Emite uma NF-e com IBS e CBS na SEFAZ simulada, sem certificado e sem internet.
 *
 * Execute com: php exemplos/emitir-nota.php
 */

declare(strict_types=1);

use DuNf\ReformaTributaria\Emissao\Destinatario;
use DuNf\ReformaTributaria\Emissao\Emissor;
use DuNf\ReformaTributaria\Emissao\Emitente;
use DuNf\ReformaTributaria\Emissao\Endereco;
use DuNf\ReformaTributaria\Emissao\ItemNota;
use DuNf\ReformaTributaria\Emissao\Nota;

require __DIR__ . '/../vendor/autoload.php';

// 1. Quem vende
$emitente = new Emitente(
    '11222333000181',
    'EMPRESA EXEMPLO LTDA',
    '111111111119',
    new Endereco('AVENIDA PAULISTA', '1000', 'BELA VISTA', '3550308', 'SAO PAULO', 'SP', '01310100')
);

// 2. Quem compra
$cliente = Destinatario::contribuinte(
    '99888777000163',
    'CLIENTE EXEMPLO LTDA',
    '222222222226',
    new Endereco('RUA DOS TESTES', '200', 'CENTRO', '3550308', 'SAO PAULO', 'SP', '01001000')
);

// 3. O que foi vendido
$itens = [
    (new ItemNota('001', 'NOTEBOOK 15 POLEGADAS', '84713012', '5102', '2', '1500.00'))
        ->comIcms('18.00')
        ->comPisCofins('1.65', '7.60'),
    (new ItemNota('002', 'CREME DENTAL 90G', '33061000', '5102', '10', '5.90'))
        ->comClassificacao('200', '200035') // higiene pessoal: reducao de 60%
        ->comIcms('18.00')
        ->comPisCofins('1.65', '7.60'),
];

// 4. Emite
$nota = new Nota(1, 1, new DateTimeImmutable('2026-12-23T10:00:00-03:00'), $emitente, $cliente, $itens);
$resultado = Emissor::simulado($emitente)->emitir($nota);

echo 'cStat:     ', $resultado->cStat(), PHP_EOL;
echo 'Motivo:    ', $resultado->motivo(), PHP_EOL;
echo 'Chave:     ', $resultado->chave(), PHP_EOL;
echo 'Protocolo: ', $resultado->protocolo(), PHP_EOL;

if ($resultado->autorizada()) {
    $arquivo = sys_get_temp_dir() . '/' . $resultado->chave() . '-procNFe.xml';
    file_put_contents($arquivo, $resultado->xml());
    echo 'XML:       ', $arquivo, PHP_EOL;
}
