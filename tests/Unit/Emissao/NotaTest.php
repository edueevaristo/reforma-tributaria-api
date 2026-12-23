<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Tests\Unit\Emissao;

use DuNf\ReformaTributaria\Emissao\Destinatario;
use DuNf\ReformaTributaria\Emissao\Emitente;
use DuNf\ReformaTributaria\Emissao\Endereco;
use DuNf\ReformaTributaria\Emissao\ItemNota;
use DuNf\ReformaTributaria\Excecao\DadoInvalidoException;
use DuNf\ReformaTributaria\Tests\Apoio\NotaExemplo;
use PHPUnit\Framework\TestCase;

final class NotaTest extends TestCase
{
    /**
     * @dataProvider dadosInvalidos
     */
    public function testRecusaDadoInvalidoComMensagemClara(callable $criar, string $mensagem): void
    {
        $this->expectException(DadoInvalidoException::class);
        $this->expectExceptionMessage($mensagem);

        $criar();
    }

    /**
     * @return array<string, array{callable, string}>
     */
    public function dadosInvalidos(): array
    {
        $endereco = NotaExemplo::endereco();

        return [
            'CNPJ com pontos' => [
                static fn () => new Emitente('11.222.333/0001-81', 'EMPRESA', '1', $endereco),
                'CNPJ do emitente',
            ],
            'documento curto' => [static fn () => Destinatario::naoContribuinte('123', 'MARIA', $endereco), 'CPF'],
            'municipio' => [static fn () => new Endereco('R', '1', 'C', '35', 'SP', 'SP', '01001000'), 'IBGE'],
            'CEP' => [static fn () => new Endereco('R', '1', 'C', '3550308', 'SP', 'SP', '01001-000'), 'CEP'],
            'NCM' => [static fn () => new ItemNota('1', 'X', '8471.30', '5102', 1, 1), 'NCM'],
            'CFOP de entrada' => [static fn () => new ItemNota('1', 'X', '84713012', '1102', 1, 1), 'CFOP'],
            'quantidade zero' => [static fn () => new ItemNota('1', 'X', '84713012', '5102', 0, 1), 'quantidade'],
            'desconto total' => [static fn () => NotaExemplo::notebook()->comDesconto('3000.00'), 'desconto'],
            'nota sem itens' => [static fn () => NotaExemplo::nota([]), 'itens'],
            'numero zero' => [static fn () => NotaExemplo::nota(null, '2026-12-23', 0), 'numero da nota'],
            'CFOP de outra UF' => [static fn () => NotaExemplo::nota([NotaExemplo::notebook('6102')]), 'comece com 5'],
        ];
    }
}
