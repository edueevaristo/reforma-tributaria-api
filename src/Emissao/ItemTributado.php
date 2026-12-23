<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use DuNf\ReformaTributaria\BaseCalculo\CalculadoraBaseCalculo;
use DuNf\ReformaTributaria\BaseCalculo\ComponentesBaseCalculo;
use DuNf\ReformaTributaria\BaseCalculo\ModeloDocumento;
use DuNf\ReformaTributaria\BaseCalculo\Natureza;
use DuNf\ReformaTributaria\Suporte\Decimal;

/**
 * Valores de ICMS, PIS e COFINS do item e a base do IBS/CBS que sai deles.
 *
 * @internal
 */
final class ItemTributado
{
    private ItemNota $item;

    private Decimal $baseIcms;

    private Decimal $valorIcms;

    private Decimal $basePisCofins;

    private Decimal $valorPis;

    private Decimal $valorCofins;

    /**
     * @param bool $pisCofinsVigentes false a partir de 2027, quando a CBS substitui os dois.
     */
    public function __construct(ItemNota $item, bool $pisCofinsVigentes)
    {
        $this->item = $item;
        $liquido = $item->valorProdutos()->subtrair($item->desconto());

        $this->baseIcms = $this->tributaIcms() ? $liquido->valorFiscal() : Decimal::zero()->valorFiscal();
        $this->valorIcms = $this->baseIcms->percentual($item->aliquotaIcms())->valorFiscal();

        // O ICMS nao entra na base do PIS e da COFINS (STF, tema 69).
        $base = $pisCofinsVigentes && !$item->aliquotaPis()->ehZero()
            ? $liquido->subtrair($this->valorIcms)
            : Decimal::zero();
        $this->basePisCofins = $base->valorFiscal();
        $this->valorPis = $this->basePisCofins->percentual($item->aliquotaPis())->valorFiscal();
        $this->valorCofins = $this->basePisCofins->percentual($item->aliquotaCofins())->valorFiscal();
    }

    public function item(): ItemNota
    {
        return $this->item;
    }

    public function tributaIcms(): bool
    {
        return !$this->item->aliquotaIcms()->ehZero();
    }

    public function tributaPisCofins(): bool
    {
        return !$this->basePisCofins->ehZero();
    }

    public function baseIcms(): Decimal
    {
        return $this->baseIcms;
    }

    public function valorIcms(): Decimal
    {
        return $this->valorIcms;
    }

    public function basePisCofins(): Decimal
    {
        return $this->basePisCofins;
    }

    public function valorPis(): Decimal
    {
        return $this->valorPis;
    }

    public function valorCofins(): Decimal
    {
        return $this->valorCofins;
    }

    /**
     * Valor do item no total da nota (vNF), sem IBS e CBS: vProd - vDesc.
     */
    public function valorLiquido(): Decimal
    {
        return $this->item->valorProdutos()->subtrair($this->item->desconto())->valorFiscal();
    }

    /**
     * vBC do IBS e da CBS, com as regras do ano (veja CalculadoraBaseCalculo).
     */
    public function baseIbsCbs(int $ano): string
    {
        $componentes = array_filter([
            'vProd' => $this->item->valorProdutos(),
            'vDesc' => $this->item->desconto(),
            'vICMS' => $this->valorIcms,
            'vPIS' => $this->valorPis,
            'vCOFINS' => $this->valorCofins,
        ], static fn (Decimal $valor): bool => !$valor->ehZero());

        return (new CalculadoraBaseCalculo())->calcular(
            new ComponentesBaseCalculo(array_map('strval', $componentes)),
            $ano,
            Natureza::bem(),
            ModeloDocumento::nfe()
        )->baseRegimeRegular();
    }
}
