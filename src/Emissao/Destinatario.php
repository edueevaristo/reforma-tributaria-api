<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use DuNf\ReformaTributaria\Excecao\DadoInvalidoException;

/**
 * Cliente que recebe a nota. Use Destinatario::contribuinte() ou Destinatario::naoContribuinte().
 */
final class Destinatario
{
    private const CONTRIBUINTE = '1';
    private const NAO_CONTRIBUINTE = '9';

    private string $documento;

    private string $nome;

    private ?string $inscricaoEstadual;

    private Endereco $endereco;

    private function __construct(string $documento, string $nome, ?string $inscricaoEstadual, Endereco $endereco)
    {
        if (preg_match('/^(\d{11}|[A-Z0-9]{12}\d{2})$/', $documento) !== 1) {
            throw new DadoInvalidoException('Informe o CPF (11) ou o CNPJ (14) sem pontuacao: ' . $documento);
        }

        $this->documento = $documento;
        $this->nome = $nome;
        $this->inscricaoEstadual = $inscricaoEstadual;
        $this->endereco = $endereco;
    }

    /**
     * Empresa com inscricao estadual (indIEDest 1).
     */
    public static function contribuinte(
        string $cnpj,
        string $nome,
        string $inscricaoEstadual,
        Endereco $endereco
    ): self {
        return new self($cnpj, $nome, $inscricaoEstadual, $endereco);
    }

    /**
     * Pessoa fisica ou empresa sem inscricao estadual (indIEDest 9). A nota sai como consumidor final.
     */
    public static function naoContribuinte(string $documento, string $nome, Endereco $endereco): self
    {
        return new self($documento, $nome, null, $endereco);
    }

    public function nome(): string
    {
        return $this->nome;
    }

    public function endereco(): Endereco
    {
        return $this->endereco;
    }

    public function ehContribuinte(): bool
    {
        return $this->inscricaoEstadual !== null;
    }

    /**
     * Campos com o nome das tags da NF-e (dest). O xNome sai fixo: e o texto que a SEFAZ exige em homologacao.
     */
    public function tags(): \stdClass
    {
        return (object) [
            strlen($this->documento) === 11 ? 'CPF' : 'CNPJ' => $this->documento,
            'xNome' => Nota::NOME_DESTINATARIO_HOMOLOGACAO,
            'indIEDest' => $this->ehContribuinte() ? self::CONTRIBUINTE : self::NAO_CONTRIBUINTE,
            'IE' => $this->inscricaoEstadual,
        ];
    }
}
