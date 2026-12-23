<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use DuNf\ReformaTributaria\Excecao\DadoInvalidoException;

/**
 * Empresa que emite a nota, no regime normal (CRT 3).
 */
final class Emitente
{
    private string $cnpj;

    private string $razaoSocial;

    private string $inscricaoEstadual;

    private Endereco $endereco;

    /**
     * @param string $cnpj 14 posicoes, sem pontuacao. Aceita o CNPJ alfanumerico.
     */
    public function __construct(string $cnpj, string $razaoSocial, string $inscricaoEstadual, Endereco $endereco)
    {
        if (preg_match('/^[A-Z0-9]{12}\d{2}$/', $cnpj) !== 1) {
            throw new DadoInvalidoException('CNPJ do emitente deve ter 14 posicoes, sem pontuacao: ' . $cnpj);
        }

        $this->cnpj = $cnpj;
        $this->razaoSocial = $razaoSocial;
        $this->inscricaoEstadual = $inscricaoEstadual;
        $this->endereco = $endereco;
    }

    public function cnpj(): string
    {
        return $this->cnpj;
    }

    public function razaoSocial(): string
    {
        return $this->razaoSocial;
    }

    public function inscricaoEstadual(): string
    {
        return $this->inscricaoEstadual;
    }

    public function endereco(): Endereco
    {
        return $this->endereco;
    }
}
