<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

/**
 * Motivo de uma nota recusada: codigo (cStat) e mensagem (xMotivo) da SEFAZ.
 */
final class Rejeicao
{
    private string $codigo;

    private string $motivo;

    public function __construct(string $codigo, string $motivo)
    {
        $this->codigo = $codigo;
        $this->motivo = 'Rejeição: ' . $motivo;
    }

    public static function doItem(string $codigo, string $motivo, int $item): self
    {
        return new self($codigo, sprintf('%s [nItem: %d]', $motivo, $item));
    }

    public function codigo(): string
    {
        return $this->codigo;
    }

    public function motivo(): string
    {
        return $this->motivo;
    }
}
