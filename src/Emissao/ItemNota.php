<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use DuNf\ReformaTributaria\Calculo\Aliquotas;
use DuNf\ReformaTributaria\Excecao\DadoInvalidoException;
use DuNf\ReformaTributaria\Suporte\Decimal;

/**
 * Produto vendido na nota.
 *
 * O construtor recebe o basico; o resto tem um valor padrao e pode ser trocado com os metodos "com":
 *
 *     (new ItemNota('001', 'NOTEBOOK', '84713012', '5102', '2', '1500.00'))
 *         ->comClassificacao('000', '000001')
 *         ->comIcms('18.00')
 *         ->comPisCofins('1.65', '7.60');
 */
final class ItemNota
{
    private string $codigo;

    private string $descricao;

    private string $ncm;

    private string $cfop;

    private Decimal $quantidade;

    private Decimal $valorUnitario;

    private string $unidade = 'UN';

    private Decimal $desconto;

    private string $cst = '000';

    private string $classificacaoTributaria = '000001';

    private ?Aliquotas $aliquotasIbsCbs = null;

    private Decimal $aliquotaIcms;

    private Decimal $aliquotaPis;

    private Decimal $aliquotaCofins;

    /**
     * @param int|float|string $quantidade
     * @param int|float|string $valorUnitario
     */
    public function __construct(
        string $codigo,
        string $descricao,
        string $ncm,
        string $cfop,
        $quantidade,
        $valorUnitario
    ) {
        if (preg_match('/^\d{8}$/', $ncm) !== 1) {
            throw new DadoInvalidoException('NCM deve ter 8 digitos, sem pontos: ' . $ncm);
        }

        if (preg_match('/^[5-6]\d{3}$/', $cfop) !== 1) {
            throw new DadoInvalidoException('CFOP de saida deve comecar com 5 ou 6: ' . $cfop);
        }

        $this->codigo = $codigo;
        $this->descricao = $descricao;
        $this->ncm = $ncm;
        $this->cfop = $cfop;
        $this->quantidade = self::positivo('quantidade', $quantidade);
        $this->valorUnitario = self::positivo('valor unitario', $valorUnitario);
        $this->desconto = Decimal::zero();
        $this->aliquotaIcms = Decimal::zero();
        $this->aliquotaPis = Decimal::zero();
        $this->aliquotaCofins = Decimal::zero();
    }

    /**
     * CST e cClassTrib do IBS/CBS (padrao: 000 e 000001, tributacao integral).
     *
     * @param Aliquotas|null $aliquotas Obrigatorias quando a lei nao fixa a aliquota do ano (a CBS a partir de 2028).
     */
    public function comClassificacao(string $cst, string $classificacaoTributaria, ?Aliquotas $aliquotas = null): self
    {
        $item = clone $this;
        $item->cst = $cst;
        $item->classificacaoTributaria = $classificacaoTributaria;
        $item->aliquotasIbsCbs = $aliquotas;

        return $item;
    }

    /**
     * ICMS tributado integralmente (CST 00). Sem esta chamada o item sai como nao tributado (CST 41).
     *
     * @param int|float|string $aliquota
     */
    public function comIcms($aliquota): self
    {
        $item = clone $this;
        $item->aliquotaIcms = self::positivo('aliquota do ICMS', $aliquota);

        return $item;
    }

    /**
     * PIS e COFINS com CST 01. A partir de 2027 eles sao extintos e a biblioteca ignora estas aliquotas.
     *
     * @param int|float|string $aliquotaPis
     * @param int|float|string $aliquotaCofins
     */
    public function comPisCofins($aliquotaPis, $aliquotaCofins): self
    {
        $item = clone $this;
        $item->aliquotaPis = self::positivo('aliquota do PIS', $aliquotaPis);
        $item->aliquotaCofins = self::positivo('aliquota da COFINS', $aliquotaCofins);

        return $item;
    }

    /**
     * @param int|float|string $valor Desconto total do item, em reais.
     */
    public function comDesconto($valor): self
    {
        $item = clone $this;
        $item->desconto = self::positivo('desconto', $valor)->valorFiscal();

        if ($item->desconto->comparar($item->valorProdutos()) >= 0) {
            throw new DadoInvalidoException('O desconto deve ser menor que o valor do item: ' . $item->desconto);
        }

        return $item;
    }

    public function comUnidade(string $unidade): self
    {
        $item = clone $this;
        $item->unidade = $unidade;

        return $item;
    }

    public function codigo(): string
    {
        return $this->codigo;
    }

    public function descricao(): string
    {
        return $this->descricao;
    }

    public function ncm(): string
    {
        return $this->ncm;
    }

    public function cfop(): string
    {
        return $this->cfop;
    }

    public function unidade(): string
    {
        return $this->unidade;
    }

    public function quantidade(): Decimal
    {
        return $this->quantidade;
    }

    public function valorUnitario(): Decimal
    {
        return $this->valorUnitario;
    }

    public function desconto(): Decimal
    {
        return $this->desconto;
    }

    /**
     * vProd: quantidade x valor unitario, com 2 casas.
     */
    public function valorProdutos(): Decimal
    {
        return $this->quantidade->multiplicar($this->valorUnitario)->valorFiscal();
    }

    public function cst(): string
    {
        return $this->cst;
    }

    public function classificacaoTributaria(): string
    {
        return $this->classificacaoTributaria;
    }

    public function aliquotasIbsCbs(): ?Aliquotas
    {
        return $this->aliquotasIbsCbs;
    }

    public function aliquotaIcms(): Decimal
    {
        return $this->aliquotaIcms;
    }

    public function aliquotaPis(): Decimal
    {
        return $this->aliquotaPis;
    }

    public function aliquotaCofins(): Decimal
    {
        return $this->aliquotaCofins;
    }

    /**
     * @param int|float|string $valor
     */
    private static function positivo(string $campo, $valor): Decimal
    {
        $decimal = Decimal::de($valor);

        if ($decimal->comparar('0') <= 0) {
            throw new DadoInvalidoException(sprintf('Informe %s maior que zero.', $campo));
        }

        return $decimal;
    }
}
