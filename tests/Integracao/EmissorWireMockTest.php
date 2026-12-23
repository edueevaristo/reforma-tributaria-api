<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Tests\Integracao;

use DuNf\ReformaTributaria\Emissao\Emissor;
use DuNf\ReformaTributaria\Tests\Apoio\NotaExemplo;
use NFePHP\Common\Exception\SoapException;

/**
 * O Emissor falando com a SEFAZ do WireMock, por HTTP.
 */
final class EmissorWireMockTest extends WireMockTestCase
{
    public function testEmiteEConsulta(): void
    {
        $emissor = Emissor::local(NotaExemplo::emitente(), $this->urlWireMock . '/sefaz/autorizado');
        $resultado = $emissor->emitir(NotaExemplo::nota());

        self::assertSame('100', $resultado->cStat());
        self::assertMatchesRegularExpression('/^135\d{12}$/', $resultado->protocolo());
        self::assertStringContainsString('<nfeProc', $resultado->xml());
        self::assertTrue($emissor->sefazDisponivel());
        self::assertSame('100', $emissor->consultar($resultado->chave()));
    }

    public function testRejeicao(): void
    {
        $resultado = Emissor::local(NotaExemplo::emitente(), $this->urlWireMock . '/sefaz/rejeicao-1091')
            ->emitir(NotaExemplo::nota());

        self::assertFalse($resultado->autorizada());
        self::assertSame('1091', $resultado->cStat());
        self::assertStringContainsString('Total de CBS', $resultado->motivo());
    }

    public function testSefazForaDoArLancaErroDeComunicacao(): void
    {
        $this->expectException(SoapException::class);

        Emissor::local(NotaExemplo::emitente(), $this->urlWireMock . '/sefaz/fora-do-ar')
            ->emitir(NotaExemplo::nota());
    }
}
