<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Tests\Unit\Emissao;

use DuNf\ReformaTributaria\Emissao\CertificadoTeste;
use DuNf\ReformaTributaria\Emissao\Emissor;
use DuNf\ReformaTributaria\Emissao\MontadorNota;
use DuNf\ReformaTributaria\Emissao\SefazSimulada;
use DuNf\ReformaTributaria\Excecao\DadoInvalidoException;
use DuNf\ReformaTributaria\Tests\Apoio\NotaExemplo;
use NFePHP\Common\Certificate;
use NFePHP\Common\Signer;
use PHPUnit\Framework\TestCase;

final class SefazSimuladaTest extends TestCase
{
    /**
     * Altera a nota antes de assinar, como faria um emissor com erro, e confere o codigo da rejeicao.
     *
     * @dataProvider notasComErro
     */
    public function testRejeitaNotaComErro(string $cStat, string $procurar, string $trocar): void
    {
        $original = (new MontadorNota())->montar(NotaExemplo::nota([NotaExemplo::notebook()]));
        $alterado = (string) preg_replace($procurar, $trocar, $original, 1);

        self::assertNotSame($original, $alterado, 'A alteracao do teste nao mudou o XML.');
        self::assertSame($cStat, $this->enviar($this->assinar($alterado)));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public function notasComErro(): array
    {
        return [
            '225 schema' => ['225', '#<NCM>\d+</NCM>#', '<NCM>ABC</NCM>'],
            '252 producao' => ['252', '#<tpAmb>2</tpAmb>#', '<tpAmb>1</tpAmb>'],
            '502 chave x campos' => ['502', '#<nNF>1</nNF>#', '<nNF>2</nNF>'],
            '598 nome do destinatario' => ['598', '#NF-E EMITIDA EM AMBIENTE[^<]+#', 'CLIENTE EXEMPLO'],
            '1115 sem IBSCBS' => ['1115', '#<IBSCBS>.*</IBSCBS>#', ''],
            '1023 cClassTrib inexistente' => ['1023', '#<cClassTrib>\d+#', '<cClassTrib>999999'],
            '1024 cClassTrib de outro CST' => ['1024', '#<cClassTrib>\d+#', '<cClassTrib>200035'],
            '1104 base' => ['1104', '#<gIBSCBS><vBC>[\d.]+#', '<gIBSCBS><vBC>3000.00'],
            '1041 IBS da UF' => ['1041', '#<vIBSUF>[\d.]+#', '<vIBSUF>9.99'],
            '1069 CBS' => ['1069', '#<vCBS>[\d.]+#', '<vCBS>9.99'],
            '1150 IBS do item' => ['1150', '#</gIBSMun><vIBS>[\d.]+#', '</gIBSMun><vIBS>9.99'],
            '564 total dos produtos' => ['564', '#(<ICMSTot>.*)<vProd>[\d.]+#', '$1<vProd>1.00'],
            '1076 total da base' => ['1076', '#<vBCIBSCBS>[\d.]+#', '<vBCIBSCBS>1.00'],
            '1085 total do IBS' => ['1085', '#(<IBSCBSTot>.*)<vIBS>[\d.]+#', '$1<vIBS>9.99'],
            '1091 total da CBS' => ['1091', '#(<IBSCBSTot>.*)<vCBS>[\d.]+#', '$1<vCBS>9.99'],
            '610 total da nota' => ['610', '#<vNF>[\d.]+#', '<vNF>1.00'],
        ];
    }

    public function testRejeitaChaveComDigitoErrado(): void
    {
        $xml = (new MontadorNota())->montar(NotaExemplo::nota());
        $xml = (string) preg_replace_callback(
            '#(Id="NFe\d{43})(\d)#',
            static fn (array $partes): string => $partes[1] . ((int) $partes[2] + 1) % 10,
            $xml
        );

        self::assertSame('253', $this->enviar($this->assinar($xml)));
    }

    public function testRejeitaNotaAlteradaDepoisDeAssinada(): void
    {
        $xml = $this->assinar((new MontadorNota())->montar(NotaExemplo::nota()));

        self::assertSame('297', $this->enviar(str_replace('NOTEBOOK', 'TECLADO', $xml)));
    }

    public function testRejeitaCertificadoDeOutraEmpresa(): void
    {
        $xml = (new MontadorNota())->montar(NotaExemplo::nota());

        self::assertSame('213', $this->enviar($this->assinar($xml, '99888777000163')));
    }

    public function testRejeitaDuplicidade(): void
    {
        $emissor = Emissor::simulado(NotaExemplo::emitente(), new SefazSimulada());
        $xml = $emissor->assinar(NotaExemplo::nota());

        self::assertSame('100', $emissor->enviar($xml)->cStat());

        $repetida = $emissor->enviar($xml);
        self::assertSame('204', $repetida->cStat());
        self::assertFalse($repetida->autorizada());
        self::assertSame('', $repetida->protocolo());
        self::assertSame($xml, $repetida->xml());

        // Mesmo numero, com outro cNF: a chave muda
        self::assertSame('539', $emissor->emitir(NotaExemplo::nota())->cStat());
        self::assertSame('100', $emissor->emitir(NotaExemplo::nota(null, '2026-12-23', 2))->cStat());
    }

    public function testLembraAsNotasNoArquivo(): void
    {
        $arquivo = (string) tempnam(sys_get_temp_dir(), 'dunf');

        try {
            $chave = Emissor::simulado(NotaExemplo::emitente(), new SefazSimulada($arquivo))
                ->emitir(NotaExemplo::nota())
                ->chave();
            $outraExecucao = Emissor::simulado(NotaExemplo::emitente(), new SefazSimulada($arquivo));

            self::assertSame('100', $outraExecucao->consultar($chave));
        } finally {
            unlink($arquivo);
        }
    }

    public function testRecusaPedidoQueNaoEXmlOuServicoDesconhecido(): void
    {
        foreach (['nao e xml', '<outro/>'] as $pedido) {
            try {
                (new SefazSimulada())->responder($pedido);
                self::fail('Deveria recusar: ' . $pedido);
            } catch (DadoInvalidoException $erro) {
                self::assertStringContainsString('SEFAZ simulada', $erro->getMessage());
            }
        }
    }

    public function testCertificadoDeTesteTemOCnpjEAvisaQueEDeTeste(): void
    {
        $certificado = Certificate::readPfx(CertificadoTeste::gerarPfx('11222333000181', 'senha'), 'senha');

        self::assertSame('11222333000181', $certificado->getCnpj());
        self::assertFalse($certificado->isExpired());
        self::assertStringContainsString('TESTE', $certificado->getCompanyName());
        self::assertStringNotContainsString('ICP-Brasil', (string) $certificado->getICP());
    }

    private function assinar(string $xml, string $cnpj = '11222333000181'): string
    {
        return Signer::sign(CertificadoTeste::gerar($cnpj), $xml, 'infNFe');
    }

    private function enviar(string $xml): string
    {
        $resposta = (new SefazSimulada())->responder(
            '<enviNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><idLote>1</idLote><indSinc>1</indSinc>'
            . $xml . '</enviNFe>'
        );
        preg_match_all('#<cStat>(\d+)</cStat>#', $resposta, $codigos);

        return (string) end($codigos[1]);
    }
}
