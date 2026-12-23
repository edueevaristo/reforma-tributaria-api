<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use DOMDocument;
use DOMElement;
use DuNf\ReformaTributaria\Excecao\DadoInvalidoException;
use NFePHP\Common\Soap\SoapBase;

/**
 * SEFAZ de mentira que roda dentro do PHP, sem internet e sem certificado ICP-Brasil.
 *
 * Diferente de um mock fixo, ela le a nota e so autoriza se as regras do ValidadorNota passarem.
 * Entra no lugar da SEFAZ pelo loadSoapClass() do NFePHP, entao o resto do codigo nao muda.
 *
 * As respostas saem marcadas como simuladas e o protocolo comeca com 999: nada aqui tem valor fiscal.
 */
final class SefazSimulada extends SoapBase
{
    private const NAMESPACE_NFE = 'http://www.portalfiscal.inf.br/nfe';
    private const VERSAO = 'SIMULADO';
    private const AVISO = ' (SIMULADO - SEM VALOR FISCAL)';

    /** @var array<string, string> protNFe das notas autorizadas, pela chave de acesso. */
    private array $autorizadas = [];

    private ?string $arquivo;

    /**
     * @param string|null $arquivo Arquivo JSON para lembrar as notas entre execucoes. Sem ele, so na memoria.
     */
    public function __construct(?string $arquivo = null)
    {
        parent::__construct();
        $this->arquivo = $arquivo;

        if ($arquivo !== null && is_file($arquivo)) {
            $this->autorizadas = (array) json_decode((string) file_get_contents($arquivo), true);
        }
    }

    /**
     * Chamado pelo NFePHP no lugar do envio pela internet. A URL e ignorada.
     *
     * @param mixed $url
     * @param mixed $operation
     * @param mixed $action
     * @param mixed $soapver
     * @param mixed $parameters
     * @param mixed $namespaces
     * @param mixed $request
     * @param mixed $soapheader
     */
    public function send(
        $url,
        $operation = '',
        $action = '',
        $soapver = SOAP_1_2,
        $parameters = [],
        $namespaces = [],
        $request = '',
        $soapheader = null
    ): string {
        return $this->responder((string) $request);
    }

    /**
     * Le o pedido (com ou sem envelope SOAP) e devolve o envelope de resposta.
     */
    public function responder(string $pedido): string
    {
        $documento = new DOMDocument();

        if ($pedido === '' || !@$documento->loadXML($pedido)) {
            throw new DadoInvalidoException('O pedido enviado para a SEFAZ simulada nao e um XML.');
        }

        $servicos = [
            'enviNFe' => ['NFeAutorizacao4', 'autorizar'],
            'consSitNFe' => ['NFeConsultaProtocolo4', 'consultar'],
            'consStatServ' => ['NFeStatusServico4', 'status'],
        ];

        foreach ($servicos as $tag => [$servico, $metodo]) {
            $elemento = $documento->getElementsByTagNameNS(self::NAMESPACE_NFE, $tag)->item(0);

            if ($elemento instanceof DOMElement) {
                return $this->envelope($servico, $this->{$metodo}($elemento));
            }
        }

        throw new DadoInvalidoException('A SEFAZ simulada atende enviNFe, consSitNFe e consStatServ.');
    }

    private function autorizar(DOMElement $lote): string
    {
        /** @var DOMDocument $documento */
        $documento = $lote->ownerDocument;
        $rejeicao = (new ValidadorNota())->validar((string) $documento->saveXML($lote));

        if ($rejeicao !== null && $rejeicao->codigo() === '225') {
            return $this->retornoLote($rejeicao->codigo(), $rejeicao->motivo(), $this->uf($lote), '');
        }

        $id = $lote->getElementsByTagName('infNFe')->item(0);
        $chave = $id instanceof DOMElement ? substr($id->getAttribute('Id'), 3) : '';
        $rejeicao ??= $this->duplicidade($chave);
        $protocolo = $rejeicao === null
            ? $this->protocolo($chave, '100', 'Autorizado o uso da NF-e' . self::AVISO, $this->digest($lote))
            : $this->protocolo($chave, $rejeicao->codigo(), $rejeicao->motivo());

        if ($rejeicao === null) {
            $this->guardar($chave, $protocolo);
        }

        return $this->retornoLote('104', 'Lote processado', substr($chave, 0, 2), $protocolo);
    }

    /**
     * A mesma chave de novo e 204; o mesmo numero com outra chave e 539.
     */
    private function duplicidade(string $chave): ?Rejeicao
    {
        if (isset($this->autorizadas[$chave])) {
            return new Rejeicao('204', 'Duplicidade de NF-e');
        }

        foreach (array_keys($this->autorizadas) as $autorizada) {
            // CNPJ, modelo, serie e numero ficam nas posicoes 7 a 34 da chave.
            if (substr((string) $autorizada, 6, 28) === substr($chave, 6, 28)) {
                return new Rejeicao(
                    '539',
                    'Duplicidade de NF-e com diferença na Chave de Acesso [chNFe: ' . $autorizada . ']'
                );
            }
        }

        return null;
    }

    private function consultar(DOMElement $consulta): string
    {
        $chave = $this->valor($consulta, 'chNFe');
        $protocolo = $this->autorizadas[$chave] ?? '';
        [$cStat, $motivo] = $protocolo === ''
            ? ['217', 'Rejeição: NF-e não consta na base de dados da SEFAZ']
            : ['100', 'Autorizado o uso da NF-e' . self::AVISO];

        return '<retConsSitNFe xmlns="' . self::NAMESPACE_NFE . '" versao="4.00"><tpAmb>2</tpAmb>'
            . $this->situacao($cStat, $motivo, substr($chave, 0, 2))
            . '<dhRecbto>' . date('c') . '</dhRecbto><chNFe>' . $chave . '</chNFe>'
            . $protocolo . '</retConsSitNFe>';
    }

    private function status(DOMElement $consulta): string
    {
        return '<retConsStatServ xmlns="' . self::NAMESPACE_NFE . '" versao="4.00"><tpAmb>2</tpAmb>'
            . $this->situacao('107', 'Serviço em Operação' . self::AVISO, $this->uf($consulta))
            . '<dhRecbto>' . date('c') . '</dhRecbto><tMed>1</tMed></retConsStatServ>';
    }

    private function retornoLote(string $cStat, string $motivo, string $uf, string $protocolo): string
    {
        return '<retEnviNFe xmlns="' . self::NAMESPACE_NFE . '" versao="4.00"><tpAmb>2</tpAmb>'
            . $this->situacao($cStat, $motivo, $uf)
            . '<dhRecbto>' . date('c') . '</dhRecbto>' . $protocolo . '</retEnviNFe>';
    }

    private function protocolo(string $chave, string $cStat, string $motivo, string $digest = ''): string
    {
        $autorizacao = $digest === ''
            ? ''
            : '<nProt>999' . str_pad((string) random_int(0, 999999999999), 12, '0', STR_PAD_LEFT) . '</nProt>'
                . '<digVal>' . $digest . '</digVal>';

        return '<protNFe xmlns="' . self::NAMESPACE_NFE . '" versao="4.00"><infProt><tpAmb>2</tpAmb>'
            . '<verAplic>' . self::VERSAO . '</verAplic><chNFe>' . $chave . '</chNFe>'
            . '<dhRecbto>' . date('c') . '</dhRecbto>' . $autorizacao
            . '<cStat>' . $cStat . '</cStat><xMotivo>' . $this->escapar($motivo) . '</xMotivo></infProt></protNFe>';
    }

    private function situacao(string $cStat, string $motivo, string $uf): string
    {
        return '<verAplic>' . self::VERSAO . '</verAplic><cStat>' . $cStat . '</cStat>'
            . '<xMotivo>' . $this->escapar($motivo) . '</xMotivo><cUF>' . $uf . '</cUF>';
    }

    private function envelope(string $servico, string $retorno): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<soap:Envelope xmlns:soap="http://www.w3.org/2003/05/soap-envelope"><soap:Body>'
            . '<nfeResultMsg xmlns="' . self::NAMESPACE_NFE . '/wsdl/' . $servico . '">' . $retorno
            . '</nfeResultMsg></soap:Body></soap:Envelope>';
    }

    private function guardar(string $chave, string $protocolo): void
    {
        $this->autorizadas[$chave] = $protocolo;

        if ($this->arquivo !== null) {
            file_put_contents($this->arquivo, json_encode($this->autorizadas), LOCK_EX);
        }
    }

    private function uf(DOMElement $elemento): string
    {
        return $this->valor($elemento, 'cUF') ?: '35';
    }

    private function digest(DOMElement $lote): string
    {
        return $this->valor($lote, 'DigestValue');
    }

    private function valor(DOMElement $elemento, string $tag): string
    {
        $no = $elemento->getElementsByTagName($tag)->item(0);

        return $no === null ? '' : trim($no->textContent);
    }

    /**
     * O xMotivo tem no maximo 255 caracteres.
     */
    private function escapar(string $motivo): string
    {
        return htmlspecialchars(mb_substr($motivo, 0, 255), ENT_XML1, 'UTF-8');
    }
}
