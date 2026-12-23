<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use DuNf\ReformaTributaria\Excecao\DadoInvalidoException;

/**
 * Endereco do emitente ou do destinatario.
 */
final class Endereco
{
    private string $logradouro;

    private string $numero;

    private string $bairro;

    private string $codigoMunicipio;

    private string $municipio;

    private string $uf;

    private string $cep;

    /**
     * @param string $codigoMunicipio Codigo IBGE com 7 digitos (ex.: 3550308 para Sao Paulo).
     */
    public function __construct(
        string $logradouro,
        string $numero,
        string $bairro,
        string $codigoMunicipio,
        string $municipio,
        string $uf,
        string $cep
    ) {
        if (preg_match('/^\d{7}$/', $codigoMunicipio) !== 1) {
            throw new DadoInvalidoException('Codigo IBGE do municipio deve ter 7 digitos: ' . $codigoMunicipio);
        }

        if (preg_match('/^\d{8}$/', $cep) !== 1) {
            throw new DadoInvalidoException('CEP deve ter 8 digitos, sem hifen: ' . $cep);
        }

        $this->logradouro = $logradouro;
        $this->numero = $numero;
        $this->bairro = $bairro;
        $this->codigoMunicipio = $codigoMunicipio;
        $this->municipio = $municipio;
        $this->uf = strtoupper($uf);
        $this->cep = $cep;
    }

    public function uf(): string
    {
        return $this->uf;
    }

    /**
     * Os 2 primeiros digitos do codigo do municipio sao o codigo da UF (cUF).
     */
    public function codigoUf(): string
    {
        return substr($this->codigoMunicipio, 0, 2);
    }

    public function codigoMunicipio(): string
    {
        return $this->codigoMunicipio;
    }

    /**
     * Campos com o nome das tags da NF-e (enderEmit e enderDest).
     */
    public function tags(): \stdClass
    {
        return (object) [
            'xLgr' => $this->logradouro,
            'nro' => $this->numero,
            'xBairro' => $this->bairro,
            'cMun' => $this->codigoMunicipio,
            'xMun' => $this->municipio,
            'UF' => $this->uf,
            'CEP' => $this->cep,
            'cPais' => '1058',
            'xPais' => 'BRASIL',
        ];
    }
}
