<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Tests\Unit\Emissao;

use DOMDocument;
use DOMXPath;
use DuNf\ReformaTributaria\Calculo\Aliquotas;
use DuNf\ReformaTributaria\Emissao\Destinatario;
use DuNf\ReformaTributaria\Emissao\Emissor;
use DuNf\ReformaTributaria\Emissao\ItemNota;
use DuNf\ReformaTributaria\Emissao\Nota;
use DuNf\ReformaTributaria\Emissao\SefazSimulada;
use DuNf\ReformaTributaria\Tests\Apoio\NotaExemplo;
use NFePHP\Common\Keys;
use NFePHP\NFe\Make;
use PHPUnit\Framework\TestCase;

final class EmissorTest extends TestCase
{
    public function testEmiteNotaAutorizada(): void
    {
        $resultado = Emissor::simulado(NotaExemplo::emitente())->emitir(NotaExemplo::nota());

        self::assertSame('100', $resultado->cStat(), $resultado->motivo());
        self::assertTrue($resultado->autorizada());
        self::assertTrue(Keys::isValid($resultado->chave()));
        self::assertMatchesRegularExpression('/^999\d{12}$/', $resultado->protocolo());
        self::assertStringContainsString('SEM VALOR FISCAL', $resultado->motivo());
    }

    public function testXmlAutorizadoPassaNoSchemaDoNfeProc(): void
    {
        $xml = Emissor::simulado(NotaExemplo::emitente())->emitir(NotaExemplo::nota())->xml();
        $documento = new DOMDocument();
        $documento->loadXML($xml);
        $schemas = dirname((string) (new \ReflectionClass(Make::class))->getFileName(), 2) . '/schemes/PL_010i';

        self::assertSame('nfeProc', $documento->documentElement->nodeName);
        self::assertTrue($documento->schemaValidate($schemas . '/procNFe_v4.00.xsd'));
    }

    /**
     * Confere a assinatura so com o openssl, sem o NFePHP, com a canonicalizacao que o XML declara.
     */
    public function testAssinaturaConfereComOpenssl(): void
    {
        $xml = Emissor::simulado(NotaExemplo::emitente())->assinar(NotaExemplo::nota());
        $documento = new DOMDocument();
        $documento->loadXML($xml);
        $valor = static fn (string $tag): string => $documento->getElementsByTagName($tag)->item(0)->textContent;
        $infNfe = $documento->getElementsByTagName('infNFe')->item(0);
        $assinado = $documento->getElementsByTagName('SignedInfo')->item(0);
        $certificado = "-----BEGIN CERTIFICATE-----\n" . chunk_split($valor('X509Certificate'), 64, "\n")
            . '-----END CERTIFICATE-----';

        self::assertSame(base64_encode(sha1($infNfe->C14N(false, false), true)), $valor('DigestValue'));
        self::assertSame(1, openssl_verify(
            $assinado->C14N(false, false),
            (string) base64_decode($valor('SignatureValue')),
            $certificado,
            OPENSSL_ALGO_SHA1
        ));
    }

    public function testDigitoVerificadorDoIdeEOMesmoDaChave(): void
    {
        for ($numero = 1; $numero <= 5; $numero++) {
            $xml = Emissor::simulado(NotaExemplo::emitente())->assinar(NotaExemplo::nota(null, '2026-12-23', $numero));

            self::assertSame(substr($this->valor($xml, '//n:infNFe/@Id'), -1), $this->valor($xml, '//n:ide/n:cDV'));
        }
    }

    public function testValoresDaReformaEm2026(): void
    {
        $xml = Emissor::simulado(NotaExemplo::emitente())->assinar(NotaExemplo::nota());

        // Item 1: 3000,00 - ICMS 540,00 - PIS 40,59 - COFINS 186,96
        self::assertSame('2232.45', $this->valor($xml, '//n:det[1]//n:gIBSCBS/n:vBC'));
        self::assertSame('2.23', $this->valor($xml, '//n:det[1]//n:vIBSUF'));
        self::assertSame('20.09', $this->valor($xml, '//n:det[1]//n:vCBS'));
        // Item 2: reducao de 60%
        self::assertSame('0.36', $this->valor($xml, '//n:det[2]//n:gCBS//n:pAliqEfet'));
        self::assertSame('0.16', $this->valor($xml, '//n:det[2]//n:vCBS'));
        self::assertSame('20.25', $this->valor($xml, '//n:IBSCBSTot//n:vCBS'));
        // Em 2026 o IBS e a CBS nao somam no total
        self::assertSame('3059.00', $this->valor($xml, '//n:vNF'));
        self::assertSame('3059.00', $this->valor($xml, '//n:vNFTot'));
    }

    public function testEm2027SaiSemPisCofinsEComCbsCheia(): void
    {
        $nota = NotaExemplo::nota([NotaExemplo::notebook()], '2027-01-04');
        $resultado = Emissor::simulado(NotaExemplo::emitente())->emitir($nota);
        $xml = $resultado->xml();

        self::assertTrue($resultado->autorizada(), $resultado->motivo());
        self::assertSame('', $this->valor($xml, '//n:det//n:PIS'));
        self::assertSame('0.00', $this->valor($xml, '//n:ICMSTot/n:vPIS'));
        self::assertSame('2460.00', $this->valor($xml, '//n:gIBSCBS/n:vBC'));
        self::assertSame('10.40', $this->valor($xml, '//n:pCBS'));
        self::assertSame('255.84', $this->valor($xml, '//n:det//n:vCBS'));
        self::assertSame('0.05', $this->valor($xml, '//n:pIBSMun'));
        self::assertSame('2.46', $this->valor($xml, '//n:det//n:vIBS'));
        // vNF sem os tributos por fora; vItem e vNFTot com eles
        self::assertSame('3000.00', $this->valor($xml, '//n:vNF'));
        self::assertSame('3258.30', $this->valor($xml, '//n:vItem'));
        self::assertSame('3258.30', $this->valor($xml, '//n:vNFTot'));
    }

    public function testAliquotaInformadaTemPrioridade(): void
    {
        $item = NotaExemplo::notebook()->comClassificacao('000', '000001', new Aliquotas('9.1234', '0.05', '0.0375'));
        $xml = Emissor::simulado(NotaExemplo::emitente())->assinar(NotaExemplo::nota([$item], '2028-01-10'));

        self::assertSame('9.1234', $this->valor($xml, '//n:pCBS'));
        self::assertSame('0.0375', $this->valor($xml, '//n:pIBSMun'));
    }

    public function testNotaComDescontoIsencaoEConsumidorFinal(): void
    {
        $cpf = Destinatario::naoContribuinte('52998224725', 'MARIA', NotaExemplo::endereco());
        $itens = [
            NotaExemplo::notebook()->comDesconto('100.00'),
            (new ItemNota('003', 'BRINDE', '33061000', '5102', '3', '1.99'))->comClassificacao('410', '410001'),
        ];
        $data = new \DateTimeImmutable('2026-12-23T10:00:00-03:00');
        $nota = new Nota(1, 7, $data, NotaExemplo::emitente(), $cpf, $itens);
        $resultado = Emissor::simulado(NotaExemplo::emitente())->emitir($nota);

        self::assertSame('100', $resultado->cStat(), $resultado->motivo());
        self::assertSame('2905.97', $this->valor($resultado->xml(), '//n:vNF'));
        self::assertSame('1', $this->valor($resultado->xml(), '//n:indFinal'));
        self::assertSame('', $this->valor($resultado->xml(), '//n:det[2]//n:gIBSCBS'));
    }

    public function testVendaInterestadual(): void
    {
        $cliente = NotaExemplo::cliente(NotaExemplo::endereco('3304557', 'RJ'));
        $data = new \DateTimeImmutable('2026-12-23T10:00:00-03:00');
        $nota = new Nota(1, 8, $data, NotaExemplo::emitente(), $cliente, [NotaExemplo::notebook('6102')]);
        $resultado = Emissor::simulado(NotaExemplo::emitente())->emitir($nota);

        self::assertTrue($resultado->autorizada(), $resultado->motivo());
        self::assertSame('2', $this->valor($resultado->xml(), '//n:idDest'));
    }

    public function testCnpjAlfanumerico(): void
    {
        $emitente = NotaExemplo::emitente('12ABC34501DE35');
        $data = new \DateTimeImmutable('2026-12-23T10:00:00-03:00');
        $nota = new Nota(1, 9, $data, $emitente, NotaExemplo::cliente(), [NotaExemplo::notebook()]);
        $resultado = Emissor::simulado($emitente)->emitir($nota);

        self::assertSame('100', $resultado->cStat(), $resultado->motivo());
        self::assertStringContainsString('12ABC34501DE35', $resultado->chave());
    }

    public function testStatusEConsulta(): void
    {
        $emissor = Emissor::simulado(NotaExemplo::emitente(), new SefazSimulada());
        $chave = $emissor->emitir(NotaExemplo::nota())->chave();

        self::assertTrue($emissor->sefazDisponivel());
        self::assertSame('100', $emissor->consultar($chave));
        self::assertSame('217', $emissor->consultar('35261211222333000181550010000001231482736153'));
    }

    private function valor(string $xml, string $consulta): string
    {
        $documento = new DOMDocument();
        $documento->loadXML($xml);
        $xpath = new DOMXPath($documento);
        $xpath->registerNamespace('n', 'http://www.portalfiscal.inf.br/nfe');
        $no = $xpath->query($consulta)->item(0);

        return $no === null ? '' : $no->textContent;
    }
}
