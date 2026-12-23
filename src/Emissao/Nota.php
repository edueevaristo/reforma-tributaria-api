<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use DuNf\ReformaTributaria\Excecao\DadoInvalidoException;

/**
 * NF-e de venda (modelo 55) para o ambiente de homologacao: e tudo o que voce precisa informar.
 * Impostos, totais, chave de acesso e XML sao montados pela biblioteca.
 */
final class Nota
{
    /** Textos que a SEFAZ exige em homologacao (rejeicao 598 quando o do destinatario e outro). */
    public const NOME_DESTINATARIO_HOMOLOGACAO = 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL';

    private const MAXIMO_ITENS = 990;

    private int $serie;

    private int $numero;

    private \DateTimeImmutable $emissao;

    private Emitente $emitente;

    private Destinatario $destinatario;

    /** @var ItemNota[] */
    private array $itens;

    private string $naturezaOperacao;

    /**
     * @param ItemNota[] $itens
     */
    public function __construct(
        int $serie,
        int $numero,
        \DateTimeInterface $emissao,
        Emitente $emitente,
        Destinatario $destinatario,
        array $itens,
        string $naturezaOperacao = 'VENDA DE MERCADORIA'
    ) {
        if ($serie < 0 || $serie > 889) {
            throw new DadoInvalidoException('A serie deve ficar entre 0 e 889: ' . $serie);
        }

        if ($numero < 1 || $numero > 999999999) {
            throw new DadoInvalidoException('O numero da nota deve ficar entre 1 e 999999999: ' . $numero);
        }

        if ($itens === [] || count($itens) > self::MAXIMO_ITENS) {
            throw new DadoInvalidoException('A nota deve ter de 1 a ' . self::MAXIMO_ITENS . ' itens.');
        }

        $this->serie = $serie;
        $this->numero = $numero;
        $this->emissao = new \DateTimeImmutable($emissao->format('Y-m-d\TH:i:sP'));
        $this->emitente = $emitente;
        $this->destinatario = $destinatario;
        $this->itens = array_values($itens);
        $this->naturezaOperacao = $naturezaOperacao;

        $this->garantirCfopDaOperacao();
    }

    public function serie(): int
    {
        return $this->serie;
    }

    public function numero(): int
    {
        return $this->numero;
    }

    public function emissao(): \DateTimeImmutable
    {
        return $this->emissao;
    }

    public function emitente(): Emitente
    {
        return $this->emitente;
    }

    public function destinatario(): Destinatario
    {
        return $this->destinatario;
    }

    /**
     * @return ItemNota[]
     */
    public function itens(): array
    {
        return $this->itens;
    }

    public function naturezaOperacao(): string
    {
        return $this->naturezaOperacao;
    }

    /**
     * Emitente e destinatario na mesma UF.
     */
    public function ehInterna(): bool
    {
        return $this->emitente->endereco()->uf() === $this->destinatario->endereco()->uf();
    }

    /**
     * CFOP 5xxx so vale dentro da UF e 6xxx so para outra UF (rejeicoes 732 e 733).
     */
    private function garantirCfopDaOperacao(): void
    {
        $inicio = $this->ehInterna() ? '5' : '6';

        foreach ($this->itens as $item) {
            if ($item->cfop()[0] !== $inicio) {
                throw new DadoInvalidoException(sprintf(
                    'Item %s: o CFOP %s nao combina com a operacao. Use um CFOP que comece com %s.',
                    $item->codigo(),
                    $item->cfop(),
                    $inicio
                ));
            }
        }
    }
}
