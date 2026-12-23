<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

/**
 * Resposta da SEFAZ (ou da SEFAZ simulada) para uma nota enviada.
 */
final class ResultadoEmissao
{
    /** 100 autorizada, 120 autorizada com alerta e 150 autorizada fora do prazo. */
    private const AUTORIZADA = ['100', '120', '150'];

    private string $cStat;

    private string $motivo;

    private string $chave;

    private string $protocolo;

    private string $xml;

    public function __construct(string $cStat, string $motivo, string $chave, string $protocolo, string $xml)
    {
        $this->cStat = $cStat;
        $this->motivo = $motivo;
        $this->chave = $chave;
        $this->protocolo = $protocolo;
        $this->xml = $xml;
    }

    public static function foiAutorizada(string $cStat): bool
    {
        return in_array($cStat, self::AUTORIZADA, true);
    }

    public function autorizada(): bool
    {
        return self::foiAutorizada($this->cStat);
    }

    /**
     * Codigo da resposta: 100 e autorizada; os demais explicam a recusa.
     */
    public function cStat(): string
    {
        return $this->cStat;
    }

    public function motivo(): string
    {
        return $this->motivo;
    }

    /**
     * Chave de acesso, com 44 posicoes.
     */
    public function chave(): string
    {
        return $this->chave;
    }

    /**
     * Numero do protocolo de autorizacao, ou vazio quando a nota foi recusada.
     */
    public function protocolo(): string
    {
        return $this->protocolo;
    }

    /**
     * XML para guardar: nfeProc (nota + protocolo) quando autorizada, ou a nota assinada quando recusada.
     */
    public function xml(): string
    {
        return $this->xml;
    }
}
