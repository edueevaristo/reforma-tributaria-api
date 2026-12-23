<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use DOMDocument;
use DOMElement;
use DuNf\ReformaTributaria\Calculo\CalculadoraIbsCbs;
use DuNf\ReformaTributaria\Calculo\ItemIbsCbs;
use DuNf\ReformaTributaria\Calculo\ResultadoDocumento;
use DuNf\ReformaTributaria\Calculo\ResultadoItem;
use DuNf\ReformaTributaria\Excecao\DadoInvalidoException;
use DuNf\ReformaTributaria\Suporte\Decimal;
use DuNf\ReformaTributaria\Transicao\Cronograma;
use DuNf\ReformaTributaria\Xml\GeradorXmlNfe;
use NFePHP\NFe\Make;

/**
 * Transforma uma Nota no XML da NF-e, ainda sem assinatura.
 *
 * O NFePHP monta as tags; esta biblioteca calcula o IBS e a CBS e gera os grupos IBSCBS e IBSCBSTot.
 */
final class MontadorNota
{
    /** Pacote de schemas da NF-e com os campos da Reforma (NT 2025.002), que acompanha o sped-nfe. */
    public const SCHEMA = 'PL_010i';

    private const HOMOLOGACAO = 2;
    private const REGIME_NORMAL = 3;
    private const SEM_GTIN = 'SEM GTIN';

    public function montar(Nota $nota): string
    {
        $ano = (int) $nota->emissao()->format('Y');
        $pisCofinsVigentes = (new Cronograma())->ano($ano)->pisCofinsVigentes();
        $itens = array_map(
            static fn (ItemNota $item): ItemTributado => new ItemTributado($item, $pisCofinsVigentes),
            $nota->itens()
        );
        $ibsCbs = $this->calcularIbsCbs($itens, $nota);

        $make = new Make(self::SCHEMA);
        $make->taginfNFe((object) ['versao' => '4.00']);
        $this->identificacao($make, $nota);
        $this->emitente($make, $nota->emitente());
        $make->tagdest($nota->destinatario()->tags());
        $make->tagenderDest($nota->destinatario()->endereco()->tags());

        foreach ($itens as $indice => $item) {
            $resultado = $ibsCbs->itens()[$indice];
            $this->produto($make, $indice + 1, $item, $this->valorComTributosPorFora($item, $resultado, $ano));
            $this->impostos($make, $indice + 1, $item, $pisCofinsVigentes);
            $make->tagIBSCBS($this->ibsCbsDoItem($resultado));
        }

        $valorNota = $this->totais($make, $itens);
        $make->tagtransp((object) ['modFrete' => 9]);
        $make->tagpag((object) ['vTroco' => null]);
        $make->tagdetPag((object) ['tPag' => '01', 'vPag' => $valorNota]);
        $make->taginfadic((object) ['infCpl' => 'Nota de homologacao, sem valor fiscal.']);

        $xml = $make->render();

        if ($make->getErrors() !== []) {
            throw new DadoInvalidoException('NF-e incompleta: ' . implode(' | ', $make->getErrors()));
        }

        return $this->usarGruposDaBiblioteca($xml, $ibsCbs);
    }

    /**
     * @param ItemTributado[] $itens
     */
    private function calcularIbsCbs(array $itens, Nota $nota): ResultadoDocumento
    {
        $ano = (int) $nota->emissao()->format('Y');
        $entradas = [];

        foreach ($itens as $indice => $tributado) {
            $entradas[] = new ItemIbsCbs(
                $indice + 1,
                $tributado->item()->cst(),
                $tributado->item()->classificacaoTributaria(),
                $tributado->baseIbsCbs($ano),
                $tributado->item()->aliquotasIbsCbs()
            );
        }

        return (new CalculadoraIbsCbs())->calcularDocumento($entradas, $nota->emissao());
    }

    private function identificacao(Make $make, Nota $nota): void
    {
        $endereco = $nota->emitente()->endereco();

        // O NFePHP sorteia o cNF e calcula a chave de acesso e o digito verificador.
        $make->tagide((object) [
            'cUF' => $endereco->codigoUf(),
            'natOp' => $nota->naturezaOperacao(),
            'mod' => 55,
            'serie' => $nota->serie(),
            'nNF' => $nota->numero(),
            'dhEmi' => $nota->emissao()->format('Y-m-d\TH:i:sP'),
            'tpNF' => 1,
            'idDest' => $nota->ehInterna() ? 1 : 2,
            'cMunFG' => $endereco->codigoMunicipio(),
            'tpImp' => 1,
            'tpEmis' => 1,
            'cDV' => 0,
            'tpAmb' => self::HOMOLOGACAO,
            'finNFe' => 1,
            'indFinal' => $nota->destinatario()->ehContribuinte() ? 0 : 1,
            'indPres' => 1,
            'procEmi' => 0,
            'verProc' => 'DuNf',
        ]);
    }

    private function emitente(Make $make, Emitente $emitente): void
    {
        $make->tagemit((object) [
            'CNPJ' => $emitente->cnpj(),
            'xNome' => $emitente->razaoSocial(),
            'IE' => $emitente->inscricaoEstadual(),
            'CRT' => self::REGIME_NORMAL,
        ]);
        $make->tagenderEmit($emitente->endereco()->tags());
    }

    private function produto(Make $make, int $numero, ItemTributado $tributado, string $valorItem): void
    {
        $item = $tributado->item();
        $quantidade = (string) $item->quantidade();
        $valorUnitario = (string) $item->valorUnitario();

        $make->tagprod((object) [
            'item' => $numero,
            'cProd' => $item->codigo(),
            'cEAN' => self::SEM_GTIN,
            'xProd' => $item->descricao(),
            'NCM' => $item->ncm(),
            'CFOP' => $item->cfop(),
            'uCom' => $item->unidade(),
            'qCom' => $quantidade,
            'vUnCom' => $valorUnitario,
            'vProd' => (string) $item->valorProdutos(),
            'cEANTrib' => self::SEM_GTIN,
            'uTrib' => $item->unidade(),
            'qTrib' => $quantidade,
            'vUnTrib' => $valorUnitario,
            'vDesc' => $item->desconto()->ehZero() ? null : (string) $item->desconto(),
            'indTot' => 1,
            'vItem' => $valorItem,
        ]);
    }

    private function impostos(Make $make, int $numero, ItemTributado $tributado, bool $pisCofinsVigentes): void
    {
        $item = $tributado->item();
        $make->tagimposto((object) ['item' => $numero]);
        $make->tagICMS((object) ($tributado->tributaIcms() ? [
            'item' => $numero,
            'orig' => 0,
            'CST' => '00',
            'modBC' => 3,
            'vBC' => (string) $tributado->baseIcms(),
            'pICMS' => (string) $item->aliquotaIcms(),
            'vICMS' => (string) $tributado->valorIcms(),
        ] : ['item' => $numero, 'orig' => 0, 'CST' => '41']));

        if (!$pisCofinsVigentes) {
            return;
        }

        // CST 01: operacao tributavel. CST 08: operacao sem incidencia.
        $tributa = $tributado->tributaPisCofins();
        $make->tagPIS((object) array_filter([
            'item' => $numero,
            'CST' => $tributa ? '01' : '08',
            'vBC' => $tributa ? (string) $tributado->basePisCofins() : null,
            'pPIS' => $tributa ? (string) $item->aliquotaPis() : null,
            'vPIS' => $tributa ? (string) $tributado->valorPis() : null,
        ]));
        $make->tagCOFINS((object) array_filter([
            'item' => $numero,
            'CST' => $tributa ? '01' : '08',
            'vBC' => $tributa ? (string) $tributado->basePisCofins() : null,
            'pCOFINS' => $tributa ? (string) $item->aliquotaCofins() : null,
            'vCOFINS' => $tributa ? (string) $tributado->valorCofins() : null,
        ]));
    }

    /**
     * So o necessario para o NFePHP abrir o grupo; o conteudo vem de usarGruposDaBiblioteca().
     */
    private function ibsCbsDoItem(ResultadoItem $resultado): \stdClass
    {
        return (object) [
            'item' => $resultado->numero(),
            'CST' => $resultado->cst(),
            'cClassTrib' => $resultado->classificacaoTributaria(),
        ];
    }

    /**
     * Informa os totais de ICMS, PIS e COFINS e devolve o valor da nota (vNF).
     *
     * O IBS e a CBS ficam fora do vNF: eles entram so no vNFTot.
     *
     * @param ItemTributado[] $itens
     */
    private function totais(Make $make, array $itens): string
    {
        $somar = static function (callable $valor) use ($itens): string {
            $total = Decimal::zero();
            foreach ($itens as $item) {
                $total = $total->somar($valor($item));
            }

            return (string) $total->valorFiscal();
        };

        $valorNota = $somar(static fn (ItemTributado $item): Decimal => $item->valorLiquido());
        $make->tagICMSTot((object) [
            'vBC' => $somar(static fn (ItemTributado $item): Decimal => $item->baseIcms()),
            'vICMS' => $somar(static fn (ItemTributado $item): Decimal => $item->valorIcms()),
            'vProd' => $somar(static fn (ItemTributado $item): Decimal => $item->item()->valorProdutos()),
            'vDesc' => $somar(static fn (ItemTributado $item): Decimal => $item->item()->desconto()),
            'vPIS' => $somar(static fn (ItemTributado $item): Decimal => $item->valorPis()),
            'vCOFINS' => $somar(static fn (ItemTributado $item): Decimal => $item->valorCofins()),
            'vNF' => $valorNota,
        ]);

        return $valorNota;
    }

    /**
     * vItem: em 2026 o IBS e a CBS sao so informativos; a partir de 2027 somam no total do item.
     *
     * O valor vai pronto porque o NFePHP decide pelo ano do servidor, e nao pela data de emissao.
     */
    private function valorComTributosPorFora(ItemTributado $item, ResultadoItem $resultado, int $ano): string
    {
        $cbs = $resultado->cbs();

        if ($ano < 2027 || $cbs === null) {
            return (string) $item->valorLiquido();
        }

        return (string) $item->valorLiquido()
            ->somar((string) $resultado->valorIbs())
            ->somar($cbs->valor())
            ->valorFiscal();
    }

    /**
     * Troca os grupos IBSCBS e IBSCBSTot pelos desta biblioteca, com os valores ja calculados e arredondados.
     */
    private function usarGruposDaBiblioteca(string $xml, ResultadoDocumento $ibsCbs): string
    {
        $documento = new DOMDocument('1.0', 'UTF-8');
        $documento->loadXML($xml);
        $gerador = new GeradorXmlNfe();

        foreach ($ibsCbs->itens() as $indice => $item) {
            $this->trocar($documento, 'IBSCBS', $indice, $gerador->grupoItem($item, $documento));
        }
        $this->trocar($documento, 'IBSCBSTot', 0, $gerador->grupoTotal($ibsCbs->totais(), $documento));

        return (string) $documento->saveXML();
    }

    private function trocar(DOMDocument $documento, string $tag, int $posicao, DOMElement $novo): void
    {
        $atual = $documento->getElementsByTagName($tag)->item($posicao);

        if ($atual === null || $atual->parentNode === null) {
            throw new \LogicException('Grupo ' . $tag . ' nao encontrado no XML montado.');
        }

        $atual->parentNode->replaceChild($novo, $atual);
    }
}
