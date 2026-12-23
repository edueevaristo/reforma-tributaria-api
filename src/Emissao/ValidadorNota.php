<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use DuNf\ReformaTributaria\BaseCalculo\CalculadoraBaseCalculo;
use DuNf\ReformaTributaria\BaseCalculo\ComponentesBaseCalculo;
use DuNf\ReformaTributaria\BaseCalculo\ModeloDocumento;
use DuNf\ReformaTributaria\BaseCalculo\Natureza;
use DuNf\ReformaTributaria\Excecao\RegraNaoEncontradaException;
use DuNf\ReformaTributaria\Suporte\Decimal;
use DuNf\ReformaTributaria\Tabelas\TabelaClassificacaoTributaria;
use NFePHP\Common\Certificate\PublicKey;
use NFePHP\Common\Exception\ValidatorException;
use NFePHP\Common\Keys;
use NFePHP\Common\Signer;
use NFePHP\Common\Validator;
use NFePHP\NFe\Make;

/**
 * Regras basicas que a SEFAZ confere ao receber uma NF-e, com os mesmos codigos de rejeicao.
 *
 * Nao cobre o que depende da SEFAZ: cadastro do emitente, cadeia ICP-Brasil e as demais regras do manual.
 */
final class ValidadorNota
{
    private const NAMESPACE_NFE = 'http://www.portalfiscal.inf.br/nfe';

    private DOMXPath $xpath;

    /**
     * Primeira rejeicao encontrada, ou null quando a nota passa em tudo.
     *
     * @param string $lote XML do enviNFe com uma nota.
     */
    public function validar(string $lote): ?Rejeicao
    {
        $erroSchema = $this->erroDeSchema($lote);

        if ($erroSchema !== null) {
            return new Rejeicao('225', 'Falha no Schema XML do lote de NFe: ' . $erroSchema);
        }

        $documento = new DOMDocument();
        $documento->loadXML($lote);
        $this->xpath = new DOMXPath($documento);
        $this->xpath->registerNamespace('n', self::NAMESPACE_NFE);
        $this->xpath->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');

        return $this->ambiente()
            ?? $this->chaveDeAcesso()
            ?? $this->assinatura($documento)
            ?? $this->destinatario()
            ?? $this->itens()
            ?? $this->totais();
    }

    private function erroDeSchema(string $lote): ?string
    {
        $pastaSpedNfe = dirname((string) (new \ReflectionClass(Make::class))->getFileName(), 2);
        $schema = $pastaSpedNfe . '/schemes/' . MontadorNota::SCHEMA . '/enviNFe_v4.00.xsd';

        try {
            Validator::isValid($lote, $schema);
        } catch (ValidatorException $erro) {
            return trim((string) preg_replace('/\s+/', ' ', $erro->getMessage()));
        }

        return null;
    }

    private function ambiente(): ?Rejeicao
    {
        return $this->texto('//n:ide/n:tpAmb') === '2'
            ? null
            : new Rejeicao('252', 'Ambiente informado diverge do Ambiente de recebimento');
    }

    private function chaveDeAcesso(): ?Rejeicao
    {
        $chave = substr($this->texto('//n:infNFe/@Id'), 3);

        if (!Keys::isValid($chave)) {
            return new Rejeicao('253', 'Digito Verificador da chave de acesso composta inválida');
        }

        $emissao = new \DateTimeImmutable($this->texto('//n:ide/n:dhEmi'));
        $documento = $this->texto('//n:emit/n:CNPJ') ?: $this->texto('//n:emit/n:CPF');
        $esperada = Keys::build(
            $this->texto('//n:ide/n:cUF'),
            $emissao->format('y'),
            $emissao->format('m'),
            $documento,
            $this->texto('//n:ide/n:mod'),
            $this->texto('//n:ide/n:serie'),
            $this->texto('//n:ide/n:nNF'),
            $this->texto('//n:ide/n:tpEmis'),
            $this->texto('//n:ide/n:cNF')
        );

        return $chave === $esperada ? null : new Rejeicao(
            '502',
            'Erro na Chave de Acesso - Campo Id não corresponde à concatenação dos campos correspondentes'
        );
    }

    /**
     * Confere o hash e a assinatura RSA e se o certificado e do emitente. A cadeia ICP-Brasil nao e conferida.
     */
    private function assinatura(DOMDocument $documento): ?Rejeicao
    {
        // Texto da nota como chegou: mover o no para outro documento mudaria os namespaces e quebraria a assinatura.
        $nota = (string) $documento->saveXML($this->nos('//n:NFe')[0]);
        $nota = str_replace('<NFe>', '<NFe xmlns="' . self::NAMESPACE_NFE . '">', $nota);

        if (!$this->assinaturaConfere($nota)) {
            return new Rejeicao('297', 'Assinatura difere do calculado');
        }

        $certificado = PublicKey::createFromContent($this->texto('//ds:X509Certificate'));

        if ($certificado->isExpired()) {
            return new Rejeicao('291', 'Certificado Assinatura Data Validade');
        }

        $cnpjCertificado = (string) $certificado->cnpj();
        $cnpjEmitente = $this->texto('//n:emit/n:CNPJ');

        return substr($cnpjCertificado, 0, 8) === substr($cnpjEmitente, 0, 8) ? null : new Rejeicao(
            '213',
            'CNPJ-Base do Emitente difere do CNPJ-Base do Certificado Digital'
        );
    }

    private function assinaturaConfere(string $xml): bool
    {
        try {
            return Signer::isSigned($xml, 'infNFe');
        } catch (\Exception $erro) {
            return false;
        }
    }

    private function destinatario(): ?Rejeicao
    {
        return $this->texto('//n:dest/n:xNome') === Nota::NOME_DESTINATARIO_HOMOLOGACAO ? null : new Rejeicao(
            '598',
            'NF-e emitida em ambiente de homologação com Razão Social do destinatário diferente de '
                . Nota::NOME_DESTINATARIO_HOMOLOGACAO
        );
    }

    private function itens(): ?Rejeicao
    {
        foreach ($this->nos('//n:det') as $item) {
            $rejeicao = $this->classificacao($item) ?? $this->base($item) ?? $this->tributosDoItem($item);

            if ($rejeicao !== null) {
                return $rejeicao;
            }
        }

        return null;
    }

    private function classificacao(DOMElement $item): ?Rejeicao
    {
        $numero = (int) $item->getAttribute('nItem');
        $codigo = $this->texto('.//n:IBSCBS/n:cClassTrib', $item);

        if ($codigo === '') {
            return Rejeicao::doItem('1115', 'Grupo IBSCBS não informado', $numero);
        }

        try {
            $classificacao = (new TabelaClassificacaoTributaria())->buscar($codigo, $this->emissao());
        } catch (RegraNaoEncontradaException $erro) {
            return Rejeicao::doItem('1023', 'Classificação Tributária do IBS/CBS informada inexistente', $numero);
        }

        return $classificacao->pertenceAoCst($this->texto('.//n:IBSCBS/n:CST', $item)) ? null : Rejeicao::doItem(
            '1024',
            'Classificação Tributária do IBS e da CBS incompatível com o CST informado',
            $numero
        );
    }

    private function base(DOMElement $item): ?Rejeicao
    {
        $base = $this->texto('.//n:gIBSCBS/n:vBC', $item);

        if ($base === '') {
            return null;
        }

        $componentes = [];
        foreach (['vProd', 'vDesc', 'vFrete', 'vSeg', 'vOutro', 'vICMS', 'vPIS', 'vCOFINS'] as $tag) {
            $componentes[$tag] = $this->texto('.//n:' . $tag, $item) ?: '0';
        }

        $esperada = (new CalculadoraBaseCalculo())->calcular(
            new ComponentesBaseCalculo($componentes),
            (int) $this->emissao()->format('Y'),
            Natureza::bem(),
            ModeloDocumento::nfe()
        )->baseRegimeRegular();

        return $this->iguais($base, $esperada) ? null : Rejeicao::doItem(
            '1104',
            'Valor da Base de cálculo do IBS e CBS difere do somatório dos valores que a compõem',
            (int) $item->getAttribute('nItem')
        );
    }

    private function tributosDoItem(DOMElement $item): ?Rejeicao
    {
        if ($this->texto('.//n:gIBSCBS/n:vBC', $item) === '') {
            return null;
        }

        $numero = (int) $item->getAttribute('nItem');

        if (!$this->tributoConfere($item, 'gIBSUF', 'IBSUF')) {
            return Rejeicao::doItem('1041', 'Valor do IBS da UF difere do calculado', $numero);
        }

        if (!$this->tributoConfere($item, 'gCBS', 'CBS')) {
            return Rejeicao::doItem('1069', 'Valor da CBS difere do calculado', $numero);
        }

        $soma = Decimal::de($this->texto('.//n:gIBSUF/n:vIBSUF', $item))
            ->somar($this->texto('.//n:gIBSMun/n:vIBSMun', $item));

        return $this->iguais($this->texto('.//n:gIBSCBS/n:vIBS', $item), $soma)
            ? null
            : Rejeicao::doItem('1150', 'Valor do IBS do Item (vIBS) difere do calculado', $numero);
    }

    /**
     * Valor = base x aliquota (a efetiva, quando ha reducao) - diferimento.
     */
    private function tributoConfere(DOMElement $item, string $grupo, string $sufixo): bool
    {
        $caminho = './/n:gIBSCBS/n:' . $grupo;
        $aliquota = $this->texto($caminho . '/n:gRed/n:pAliqEfet', $item)
            ?: $this->texto($caminho . '/n:p' . $sufixo, $item);
        $diferido = $this->texto($caminho . '/n:gDif/n:vDif', $item) ?: '0';
        $esperado = Decimal::de($this->texto('.//n:gIBSCBS/n:vBC', $item))
            ->percentual($aliquota)
            ->valorFiscal()
            ->subtrair($diferido);

        return $this->iguais($this->texto($caminho . '/n:v' . $sufixo, $item), $esperado);
    }

    private function totais(): ?Rejeicao
    {
        $regras = [
            [
                '564',
                '//n:ICMSTot/n:vProd',
                '//n:prod/n:vProd',
                'Total do Produto / Serviço difere do somatório dos itens',
            ],
            ['1076', '//n:vBCIBSCBS', '//n:gIBSCBS/n:vBC', 'Total da BC do IBS e da CBS difere da soma dos itens'],
            ['1085', '//n:IBSCBSTot//n:vIBS', '//n:gIBSCBS/n:vIBS', 'Total do IBS difere da soma do vIBS dos itens'],
            ['1091', '//n:IBSCBSTot//n:vCBS', '//n:gIBSCBS//n:vCBS', 'Total de CBS difere da soma dos itens'],
        ];

        foreach ($regras as [$codigo, $total, $parcelas, $motivo]) {
            if (!$this->iguais($this->texto($total) ?: '0', $this->somar($parcelas))) {
                return new Rejeicao($codigo, $motivo);
            }
        }

        $valorNota = $this->somar('//n:prod/n:vProd')->subtrair($this->somar('//n:prod/n:vDesc'));
        foreach (['vST', 'vFCPST', 'vFrete', 'vSeg', 'vOutro', 'vII', 'vIPI', 'vIPIDevol'] as $tag) {
            $valorNota = $valorNota->somar($this->texto('//n:ICMSTot/n:' . $tag) ?: '0');
        }

        return $this->iguais($this->texto('//n:ICMSTot/n:vNF'), $valorNota)
            ? null
            : new Rejeicao('610', 'Total da NF difere do somatório dos Valores compõe o valor Total da NF.');
    }

    private function emissao(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->texto('//n:ide/n:dhEmi'));
    }

    private function somar(string $consulta): Decimal
    {
        $soma = Decimal::zero();

        foreach ($this->xpath->query($consulta) ?: [] as $no) {
            $soma = $soma->somar($no->textContent);
        }

        return $soma;
    }

    /**
     * @param string|Decimal $valor
     * @param string|Decimal $outro
     */
    private function iguais($valor, $outro): bool
    {
        return Decimal::de($valor)->comparar($outro) === 0;
    }

    private function texto(string $consulta, ?DOMNode $contexto = null): string
    {
        $nos = $this->xpath->query($consulta, $contexto);
        $no = $nos === false ? null : $nos->item(0);

        return $no === null ? '' : trim($no->textContent);
    }

    /**
     * @return DOMElement[]
     */
    private function nos(string $consulta): array
    {
        $elementos = [];

        foreach ($this->xpath->query($consulta) ?: [] as $no) {
            if ($no instanceof DOMElement) {
                $elementos[] = $no;
            }
        }

        return $elementos;
    }
}
