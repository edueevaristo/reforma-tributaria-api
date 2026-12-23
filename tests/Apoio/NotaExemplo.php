<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Tests\Apoio;

use DuNf\ReformaTributaria\Emissao\Destinatario;
use DuNf\ReformaTributaria\Emissao\Emitente;
use DuNf\ReformaTributaria\Emissao\Endereco;
use DuNf\ReformaTributaria\Emissao\ItemNota;
use DuNf\ReformaTributaria\Emissao\Nota;

/**
 * Dados prontos para os testes de emissao.
 */
final class NotaExemplo
{
    public static function emitente(string $cnpj = '11222333000181'): Emitente
    {
        return new Emitente($cnpj, 'EMPRESA EXEMPLO LTDA', '111111111119', self::endereco());
    }

    public static function endereco(string $codigoMunicipio = '3550308', string $uf = 'SP'): Endereco
    {
        return new Endereco('RUA DOS TESTES', '200', 'CENTRO', $codigoMunicipio, 'MUNICIPIO', $uf, '01001000');
    }

    public static function cliente(?Endereco $endereco = null): Destinatario
    {
        return Destinatario::contribuinte(
            '99888777000163',
            'CLIENTE EXEMPLO LTDA',
            '222222222226',
            $endereco ?? self::endereco()
        );
    }

    public static function notebook(string $cfop = '5102'): ItemNota
    {
        return (new ItemNota('001', 'NOTEBOOK 15 POLEGADAS', '84713012', $cfop, '2', '1500.00'))
            ->comIcms('18.00')
            ->comPisCofins('1.65', '7.60');
    }

    public static function cremeDental(): ItemNota
    {
        return (new ItemNota('002', 'CREME DENTAL 90G', '33061000', '5102', '10', '5.90'))
            ->comClassificacao('200', '200035')
            ->comIcms('18.00')
            ->comPisCofins('1.65', '7.60');
    }

    /**
     * @param ItemNota[]|null $itens
     */
    public static function nota(?array $itens = null, string $emissao = '2026-12-23', int $numero = 1): Nota
    {
        return new Nota(
            1,
            $numero,
            new \DateTimeImmutable($emissao . 'T10:00:00-03:00'),
            self::emitente(),
            self::cliente(),
            $itens ?? [self::notebook(), self::cremeDental()]
        );
    }
}
