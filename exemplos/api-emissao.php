<?php

/**
 * API de exemplo para emitir notas pelo Postman, usando a SEFAZ simulada. So para uso na sua maquina.
 *
 * Suba com: php -S localhost:8090 exemplos/api-emissao.php
 *
 * GET    /status            servico em operacao
 * POST   /notas             emite uma nota (JSON)
 * GET    /notas/{chave}     consulta pela chave de acesso
 * GET    /notas/{chave}/xml baixa o XML autorizado
 * DELETE /notas             apaga as notas emitidas
 * POST   /sefaz             recebe um envelope SOAP ou XML pronto, como um web service da SEFAZ
 */

declare(strict_types=1);

use DuNf\ReformaTributaria\Calculo\Aliquotas;
use DuNf\ReformaTributaria\Emissao\Destinatario;
use DuNf\ReformaTributaria\Emissao\Emissor;
use DuNf\ReformaTributaria\Emissao\Emitente;
use DuNf\ReformaTributaria\Emissao\Endereco;
use DuNf\ReformaTributaria\Emissao\ItemNota;
use DuNf\ReformaTributaria\Emissao\Nota;
use DuNf\ReformaTributaria\Emissao\SefazSimulada;
use DuNf\ReformaTributaria\Excecao\ReformaTributariaException;

require __DIR__ . '/../vendor/autoload.php';

$pasta = sys_get_temp_dir() . '/dunf-emissao';
$metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$caminho = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
$corpo = (string) file_get_contents('php://input');

if (!is_dir($pasta)) {
    mkdir($pasta, 0700, true);
}

try {
    $sefaz = new SefazSimulada($pasta . '/notas.json');
    $rota = $metodo . ' ' . preg_replace('#/[0-9A-Z]{44}#', '/{chave}', $caminho);
    $chave = preg_match('#/([0-9A-Z]{44})#', $caminho, $partes) === 1 ? $partes[1] : '';

    switch ($rota) {
        case 'GET /status':
            responder(200, ['disponivel' => Emissor::simulado(emitentePadrao(), $sefaz)->sefazDisponivel()]);
            break;
        case 'POST /notas':
            emitir($corpo, $sefaz, $pasta);
            break;
        case 'GET /notas/{chave}':
            $cStat = Emissor::simulado(emitentePadrao(), $sefaz)->consultar($chave);
            responder($cStat === '100' ? 200 : 404, ['chave' => $chave, 'cStat' => $cStat]);
            break;
        case 'GET /notas/{chave}/xml':
            $arquivo = $pasta . '/' . $chave . '.xml';
            is_file($arquivo)
                ? responderXml((string) file_get_contents($arquivo))
                : responder(404, ['erro' => 'Nota nao encontrada.']);
            break;
        case 'DELETE /notas':
            array_map('unlink', glob($pasta . '/*') ?: []);
            responder(200, ['mensagem' => 'Notas apagadas.']);
            break;
        case 'POST /sefaz':
            responderXml($sefaz->responder($corpo));
            break;
        default:
            responder(404, ['erro' => 'Rota nao encontrada: ' . $metodo . ' ' . $caminho]);
    }
} catch (ReformaTributariaException $erro) {
    responder(422, ['erro' => $erro->getMessage()]);
}

function emitir(string $corpo, SefazSimulada $sefaz, string $pasta): void
{
    $dados = json_decode($corpo, true);

    if (!is_array($dados) || !isset($dados['numero'], $dados['itens'], $dados['destinatario'])) {
        responder(422, ['erro' => 'Envie um JSON com numero, destinatario e itens.']);

        return;
    }

    $emitente = isset($dados['emitente'])
        ? new Emitente(
            (string) $dados['emitente']['cnpj'],
            (string) $dados['emitente']['razaoSocial'],
            (string) $dados['emitente']['inscricaoEstadual'],
            endereco($dados['emitente']['endereco'])
        )
        : emitentePadrao();
    $nota = new Nota(
        (int) ($dados['serie'] ?? 1),
        (int) $dados['numero'],
        new DateTimeImmutable((string) ($dados['emissao'] ?? 'now')),
        $emitente,
        destinatario($dados['destinatario']),
        array_map('item', $dados['itens'])
    );
    $resultado = Emissor::simulado($emitente, $sefaz)->emitir($nota);

    if ($resultado->autorizada()) {
        file_put_contents($pasta . '/' . $resultado->chave() . '.xml', $resultado->xml());
    }

    responder($resultado->autorizada() ? 201 : 422, [
        'autorizada' => $resultado->autorizada(),
        'cStat' => $resultado->cStat(),
        'motivo' => $resultado->motivo(),
        'chave' => $resultado->chave(),
        'protocolo' => $resultado->protocolo(),
    ]);
}

function emitentePadrao(): Emitente
{
    return new Emitente('11222333000181', 'EMPRESA EXEMPLO LTDA', '111111111119', new Endereco(
        'AVENIDA PAULISTA',
        '1000',
        'BELA VISTA',
        '3550308',
        'SAO PAULO',
        'SP',
        '01310100'
    ));
}

/**
 * @param array<string, mixed> $dados
 */
function destinatario(array $dados): Destinatario
{
    $endereco = endereco($dados['endereco']);

    return isset($dados['inscricaoEstadual'])
        ? Destinatario::contribuinte(
            (string) $dados['documento'],
            (string) $dados['nome'],
            (string) $dados['inscricaoEstadual'],
            $endereco
        )
        : Destinatario::naoContribuinte((string) $dados['documento'], (string) $dados['nome'], $endereco);
}

/**
 * @param array<string, string> $dados
 */
function endereco(array $dados): Endereco
{
    return new Endereco(
        $dados['logradouro'],
        $dados['numero'],
        $dados['bairro'],
        $dados['codigoMunicipio'],
        $dados['municipio'],
        $dados['uf'],
        $dados['cep']
    );
}

/**
 * @param array<string, mixed> $dados
 */
function item(array $dados): ItemNota
{
    $item = new ItemNota(
        (string) $dados['codigo'],
        (string) $dados['descricao'],
        (string) $dados['ncm'],
        (string) $dados['cfop'],
        $dados['quantidade'],
        $dados['valorUnitario']
    );

    if (isset($dados['cst'], $dados['cClassTrib'])) {
        $aliquotas = isset($dados['aliquotaCbs']) ? new Aliquotas($dados['aliquotaCbs']) : null;
        $item = $item->comClassificacao((string) $dados['cst'], (string) $dados['cClassTrib'], $aliquotas);
    }

    if (isset($dados['desconto'])) {
        $item = $item->comDesconto($dados['desconto']);
    }

    if (isset($dados['icms'])) {
        $item = $item->comIcms($dados['icms']);
    }

    return isset($dados['pis'], $dados['cofins']) ? $item->comPisCofins($dados['pis'], $dados['cofins']) : $item;
}

/**
 * @param array<string, mixed> $dados
 */
function responder(int $status, array $dados): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($dados, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
}

function responderXml(string $xml): void
{
    header('Content-Type: application/xml; charset=utf-8');
    echo $xml;
}
