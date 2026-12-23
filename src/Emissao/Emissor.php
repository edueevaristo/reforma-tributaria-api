<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use NFePHP\Common\Certificate;
use NFePHP\Common\Soap\SoapCurl;
use NFePHP\Common\Soap\SoapInterface;
use NFePHP\NFe\Common\Standardize;
use NFePHP\NFe\Complements;
use NFePHP\NFe\Tools;

/**
 * Emite a nota: monta o XML, assina, envia e le a resposta.
 *
 *     $emissor = Emissor::simulado($emitente);
 *     $resultado = $emissor->emitir($nota);
 *     $resultado->autorizada(); // true
 *
 * Trabalha sempre no ambiente de homologacao (tpAmb 2).
 */
final class Emissor
{
    private const HOMOLOGACAO = 2;
    private const ENVIO_SINCRONO = 1;

    private Tools $tools;

    private function __construct(Emitente $emitente, Certificate $certificado, SoapInterface $sefaz)
    {
        $this->tools = new Tools((string) json_encode([
            'tpAmb' => self::HOMOLOGACAO,
            'razaosocial' => $emitente->razaoSocial(),
            'cnpj' => $emitente->cnpj(),
            'siglaUF' => $emitente->endereco()->uf(),
            'schemes' => MontadorNota::SCHEMA,
            'versao' => '4.00',
        ]), $certificado);
        $this->tools->model(55);
        $this->tools->loadSoapClass($sefaz);
    }

    /**
     * Sem SEFAZ e sem certificado: tudo roda na sua maquina.
     */
    public static function simulado(Emitente $emitente, ?SefazSimulada $sefaz = null): self
    {
        return new self($emitente, CertificadoTeste::gerar($emitente->cnpj()), $sefaz ?? new SefazSimulada());
    }

    /**
     * Servidor local, como o WireMock, com certificado de teste.
     *
     * @param string $urlBase Ex.: http://localhost:8089/sefaz/autorizado
     */
    public static function local(Emitente $emitente, string $urlBase): self
    {
        return new self($emitente, CertificadoTeste::gerar($emitente->cnpj()), new SefazLocal($urlBase));
    }

    /**
     * Homologacao de verdade. Exige certificado A1 da ICP-Brasil e emitente credenciado na SEFAZ da UF.
     *
     * @param string $pfx Conteudo do arquivo .pfx.
     */
    public static function homologacao(Emitente $emitente, string $pfx, string $senha): self
    {
        return new self($emitente, Certificate::readPfx($pfx, $senha), new SoapCurl());
    }

    public function emitir(Nota $nota): ResultadoEmissao
    {
        return $this->enviar($this->assinar($nota));
    }

    /**
     * XML assinado e conferido no schema da NF-e, sem enviar.
     */
    public function assinar(Nota $nota): string
    {
        return $this->tools->signNFe((new MontadorNota())->montar($nota));
    }

    /**
     * Envia um XML ja assinado.
     */
    public function enviar(string $xmlAssinado): ResultadoEmissao
    {
        $resposta = $this->tools->sefazEnviaLote([$xmlAssinado], date('ymdHis'), self::ENVIO_SINCRONO);
        $retorno = (new Standardize($resposta))->toStd();

        // Sem protNFe, a SEFAZ recusou o lote inteiro (ex.: 225, falha de schema).
        $situacao = $retorno->protNFe->infProt ?? $retorno;
        $cStat = (string) $situacao->cStat;

        return new ResultadoEmissao(
            $cStat,
            (string) $situacao->xMotivo,
            $this->chave($xmlAssinado),
            (string) ($situacao->nProt ?? ''),
            ResultadoEmissao::foiAutorizada($cStat) ? Complements::toAuthorize($xmlAssinado, $resposta) : $xmlAssinado
        );
    }

    /**
     * cStat da nota na SEFAZ: 100 autorizada, 217 nao encontrada.
     */
    public function consultar(string $chave): string
    {
        return (string) (new Standardize($this->tools->sefazConsultaChave($chave)))->toStd()->cStat;
    }

    /**
     * true quando o servico esta em operacao (cStat 107).
     */
    public function sefazDisponivel(): bool
    {
        return (string) (new Standardize($this->tools->sefazStatus()))->toStd()->cStat === '107';
    }

    private function chave(string $xml): string
    {
        return preg_match('/Id="NFe([A-Z0-9]{44})"/', $xml, $partes) === 1 ? $partes[1] : '';
    }
}
