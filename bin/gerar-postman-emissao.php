<?php

/**
 * Gera a colecao do Postman que emite notas na SEFAZ simulada (exemplos/api-emissao.php).
 *
 * Saida:
 * - postman/emissao-nfe.postman_collection.json
 * - postman/emissao-local.postman_environment.json
 *
 * Uso: php bin/gerar-postman-emissao.php
 */

declare(strict_types=1);

const API_PADRAO = 'http://localhost:8090';
const JSON_LEGIVEL = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

/**
 * @param array<int, array<string, mixed>> $itens
 */
function nota(int $numero, string $emissao, array $itens): string
{
    return (string) json_encode([
        'serie' => 1,
        'numero' => $numero,
        'emissao' => $emissao . 'T10:00:00-03:00',
        'destinatario' => [
            'documento' => '99888777000163',
            'nome' => 'CLIENTE EXEMPLO LTDA',
            'inscricaoEstadual' => '222222222226',
            'endereco' => [
                'logradouro' => 'RUA DOS TESTES',
                'numero' => '200',
                'bairro' => 'CENTRO',
                'codigoMunicipio' => '3550308',
                'municipio' => 'SAO PAULO',
                'uf' => 'SP',
                'cep' => '01001000',
            ],
        ],
        'itens' => $itens,
    ], JSON_LEGIVEL);
}

/**
 * @param array<string, string> $campos
 * @return array<string, string>
 */
function notebook(array $campos = []): array
{
    return $campos + [
        'codigo' => '001',
        'descricao' => 'NOTEBOOK 15 POLEGADAS',
        'ncm' => '84713012',
        'cfop' => '5102',
        'quantidade' => '2',
        'valorUnitario' => '1500.00',
        'cst' => '000',
        'cClassTrib' => '000001',
        'icms' => '18.00',
        'pis' => '1.65',
        'cofins' => '7.60',
    ];
}

/**
 * @param string[] $testes
 * @param string[] $antes Script executado antes do envio.
 * @return array<string, mixed>
 */
function passo(
    string $nome,
    string $metodo,
    string $caminho,
    string $descricao,
    array $testes,
    ?string $corpo = null,
    string $tipo = 'json',
    array $antes = []
): array {
    $requisicao = [
        'method' => $metodo,
        'header' => [],
        'url' => [
            'raw' => '{{API_URL}}/' . $caminho,
            'host' => ['{{API_URL}}'],
            'path' => explode('/', $caminho),
        ],
        'description' => $descricao,
    ];

    if ($corpo !== null) {
        $requisicao['header'][] = ['key' => 'Content-Type', 'value' => 'application/' . $tipo];
        $requisicao['body'] = [
            'mode' => 'raw',
            'raw' => $corpo,
            'options' => ['raw' => ['language' => $tipo]],
        ];
    }

    $eventos = [['listen' => 'test', 'script' => ['type' => 'text/javascript', 'exec' => $testes]]];

    if ($antes !== []) {
        $eventos[] = ['listen' => 'prerequest', 'script' => ['type' => 'text/javascript', 'exec' => $antes]];
    }

    return ['name' => $nome, 'event' => $eventos, 'request' => $requisicao];
}

/**
 * @return string[]
 */
function testesNota(int $http, string $cStat): array
{
    return [
        "pm.test('HTTP {$http}', () => pm.response.to.have.status({$http}));",
        "pm.test('cStat {$cStat}', () => pm.expect(pm.response.json().cStat).to.eql('{$cStat}'));",
    ];
}

$contemXml = static fn (string $nome, string $trecho): string =>
    "pm.test('{$nome}', () => pm.expect(pm.response.text()).to.include('{$trecho}'));";
$ok = "pm.test('HTTP 200', () => pm.response.to.have.status(200));";
$reduzido = notebook([
    'codigo' => '002',
    'descricao' => 'CREME DENTAL 90G',
    'ncm' => '33061000',
    'quantidade' => '10',
    'valorUnitario' => '5.90',
    'cst' => '200',
    'cClassTrib' => '200035',
]);

$passos = [
    passo('01 | Status da SEFAZ', 'GET', 'status', 'Confere se a SEFAZ simulada está em operação (cStat 107).', [
        $ok,
        "pm.test('Disponível', () => pm.expect(pm.response.json().disponivel).to.eql(true));",
    ]),
    passo('02 | Limpar Notas', 'DELETE', 'notas', 'Apaga as notas de execuções anteriores.', [$ok]),
    passo(
        '03 | Emitir Nota | cStat 100',
        'POST',
        'notas',
        "Monta, calcula IBS e CBS, assina e envia uma NF-e com dois itens.\n\n"
            . 'Guarda a chave de acesso na variável `CHAVE` para os próximos passos.',
        array_merge(testesNota(201, '100'), [
            "pm.test('Chave com 44 posições', () => pm.expect(pm.response.json().chave).to.have.lengthOf(44));",
            "pm.collectionVariables.set('CHAVE', pm.response.json().chave);",
        ]),
        nota(1, '2026-12-23', [notebook(), $reduzido])
    ),
    passo(
        '04 | Consultar Nota',
        'GET',
        'notas/{{CHAVE}}',
        'Consulta a nota pela chave de acesso.',
        testesNota(200, '100')
    ),
    passo(
        '05 | Baixar XML Autorizado',
        'GET',
        'notas/{{CHAVE}}/xml',
        'XML `nfeProc`: a nota assinada com o protocolo. Guarda o XML para o passo 08.',
        [
            $ok,
            $contemXml('Tem protocolo', '<nProt>999'),
            $contemXml('Tem IBS e CBS', '<IBSCBSTot>'),
            "pm.collectionVariables.set('XML', pm.response.text());",
        ]
    ),
    passo(
        '06 | Mesmo Número de Novo | cStat 539',
        'POST',
        'notas',
        'Repete a série e o número da nota 1. A SEFAZ recusa por duplicidade.',
        testesNota(422, '539'),
        nota(1, '2026-12-23', [notebook()])
    ),
    passo(
        '07 | Emitir Nota de 2027 | cStat 100',
        'POST',
        'notas',
        'Em 2027 a CBS é de 10,4%, o IBS é 0,05% + 0,05% e a nota sai sem PIS e COFINS.',
        array_merge(testesNota(201, '100'), [
            "pm.collectionVariables.set('CHAVE_2027', pm.response.json().chave);",
        ]),
        nota(2, '2027-01-04', [notebook()])
    ),
    passo(
        '07b | XML da Nota de 2027',
        'GET',
        'notas/{{CHAVE_2027}}/xml',
        'Confere os valores da nota de 2027.',
        [
            $ok,
            $contemXml('CBS 10,40%', '<pCBS>10.40</pCBS>'),
            $contemXml('Total com IBS e CBS', '<vNFTot>3258.30</vNFTot>'),
        ]
    ),
    passo(
        '08 | Nota Alterada Depois de Assinada | cStat 297',
        'POST',
        'sefaz',
        "Troca a descrição do produto no XML do passo 05 e envia direto para a SEFAZ simulada.\n\n"
            . 'A assinatura deixa de conferir e a nota é recusada.',
        [$ok, $contemXml('cStat 297', '<cStat>297</cStat>')],
        '{{LOTE}}',
        'xml',
        [
            "const nota = pm.collectionVariables.get('XML').match(/<NFe[\\s\\S]*<\\/NFe>/)[0];",
            "const alterada = nota.replace('NOTEBOOK', 'TECLADO');",
            "const abertura = '<enviNFe xmlns=\"http://www.portalfiscal.inf.br/nfe\" versao=\"4.00\">';",
            "pm.collectionVariables.set('LOTE', abertura",
            "    + '<idLote>1</idLote><indSinc>1</indSinc>' + alterada + '</enviNFe>');",
        ]
    ),
    passo(
        '09 | CFOP Errado | HTTP 422',
        'POST',
        'notas',
        'CFOP 6102 em venda dentro do estado. A biblioteca avisa antes de montar o XML.',
        [
            "pm.test('HTTP 422', () => pm.response.to.have.status(422));",
            "pm.test('Explica o erro', () => pm.expect(pm.response.json().erro).to.include('CFOP'));",
        ],
        nota(3, '2026-12-23', [notebook(['cfop' => '6102'])])
    ),
];

$colecao = [
    'info' => [
        'name' => 'Emissão de NF-e - ReformaTributária',
        'description' => "Emite NF-e com IBS e CBS na SEFAZ simulada do pacote "
            . "[du-nf/reforma-tributaria](https://github.com/edueevaristo/reforma-tributaria-api), "
            . "sem certificado digital e sem internet.\n\n"
            . "1. Suba a API de exemplo: `php -S localhost:8090 exemplos/api-emissao.php`.\n"
            . "2. Selecione o ambiente **Emissão local**.\n"
            . "3. Rode a coleção inteira, na ordem (**Run collection**).\n\n"
            . "As notas são simuladas e não têm valor fiscal.\n\n"
            . 'Coleção gerada por `bin/gerar-postman-emissao.php`. Não edite à mão: rode o script de novo.',
        'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
    ],
    'item' => $passos,
    'variable' => [
        ['key' => 'API_URL', 'value' => API_PADRAO],
        ['key' => 'CHAVE', 'value' => ''],
        ['key' => 'CHAVE_2027', 'value' => ''],
        ['key' => 'XML', 'value' => ''],
        ['key' => 'LOTE', 'value' => ''],
    ],
];
$ambiente = [
    'name' => 'Emissão local',
    'values' => [['key' => 'API_URL', 'value' => API_PADRAO, 'type' => 'default', 'enabled' => true]],
    '_postman_variable_scope' => 'environment',
];

$destino = dirname(__DIR__) . '/postman';
file_put_contents($destino . '/emissao-nfe.postman_collection.json', json_encode($colecao, JSON_LEGIVEL) . "\n");
file_put_contents($destino . '/emissao-local.postman_environment.json', json_encode($ambiente, JSON_LEGIVEL) . "\n");
echo 'Colecao gerada com ', count($passos), " requisicoes em postman/\n";
