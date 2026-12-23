# Emissão de NF-e

Como emitir uma NF-e com IBS e CBS, na SEFAZ simulada ou na homologação de verdade.

## Dá para emitir com um certificado simulado?

| Onde | Certificado simulado | O que você consegue |
|---|---|---|
| `SefazSimulada` (esta biblioteca) | Funciona | Testar cálculo, XML, assinatura e rejeições, sem internet |
| WireMock (`wiremock/`) | Funciona | Testar o envio por HTTP e o tratamento de cada resposta |
| SEFAZ, ambiente de homologação | **Não funciona** | Precisa de certificado ICP-Brasil e de emitente credenciado na UF |
| SEFAZ, ambiente de produção | **Não funciona** | Esta biblioteca não envia para produção |

O motivo: a SEFAZ confere a cadeia do certificado e recusa o que não é da ICP-Brasil (rejeições 283 e 285 na conexão, 293 e 295 na assinatura). A lista está no [manual da NF-e](https://moc.sped.fazenda.pr.gov.br/NFe_NFCe/RegrasDeValida%C3%A7%C3%A3o.html), e os [requisitos de credenciamento do Paraná](https://sped.fazenda.pr.gov.br/NFe/Pagina/Regras-de-Credenciamento) mostram o certificado como exigência também para homologação.

## Instalação

```bash
composer require du-nf/reforma-tributaria nfephp-org/sped-nfe
```

O NFePHP usa as extensões `soap`, `openssl`, `curl` e `mbstring`. No Windows, confira se elas estão ligadas no `php.ini`.

## Como funciona

```
Nota  ->  MontadorNota  ->  Tools (NFePHP)  ->  SEFAZ  ->  ResultadoEmissao
dados     impostos + XML    assina e envia      responde   autorizada? chave, protocolo, XML
```

| Classe | Papel |
|---|---|
| `Nota`, `Emitente`, `Destinatario`, `Endereco`, `ItemNota` | Os dados que você informa. Dado inválido lança `DadoInvalidoException` com a explicação. |
| `MontadorNota` | Calcula os impostos e gera o XML sem assinatura. |
| `Emissor` | Assina, envia e lê a resposta. É a classe que você usa no dia a dia. |
| `ResultadoEmissao` | `autorizada()`, `cStat()`, `motivo()`, `chave()`, `protocolo()` e `xml()`. |
| `SefazSimulada` | Entra no lugar da SEFAZ e confere a nota com o `ValidadorNota`. |
| `CertificadoTeste` | Gera o certificado de teste. |

O código completo está em [`exemplos/emitir-nota.php`](../exemplos/emitir-nota.php).

## Três jeitos de emitir

```php
// 1. SEFAZ simulada, dentro do PHP
$emissor = Emissor::simulado($emitente);

// 2. WireMock, por HTTP (cenários em docs/wiremock.md)
$emissor = Emissor::local($emitente, 'http://localhost:8089/sefaz/autorizado');

// 3. Homologação da SEFAZ, com o seu certificado A1
$emissor = Emissor::homologacao($emitente, file_get_contents('certificado.pfx'), $senha);

$resultado = $emissor->emitir($nota);
```

Nunca coloque o `.pfx` nem a senha no repositório.

Outros métodos do `Emissor`:

```php
$emissor->sefazDisponivel();      // true quando o serviço está em operação
$emissor->consultar($chave);      // '100' autorizada, '217' não encontrada
$xml = $emissor->assinar($nota);  // só o XML assinado, sem enviar
$emissor->enviar($xml);           // envia um XML já assinado
```

A `SefazSimulada` guarda as notas na memória. Para lembrar delas entre execuções, informe um arquivo:

```php
$emissor = Emissor::simulado($emitente, new SefazSimulada(__DIR__ . '/notas.json'));
```

## Impostos do item

```php
(new ItemNota('001', 'NOTEBOOK', '84713012', '5102', '2', '1500.00'))
    ->comClassificacao('000', '000001')  // IBS/CBS; é o padrão
    ->comIcms('18.00')                   // sem esta linha: CST 41, não tributado
    ->comPisCofins('1.65', '7.60')       // sem esta linha: CST 08, sem incidência
    ->comDesconto('100.00');
```

| | 2026 | 2027 |
|---|---|---|
| Base do IBS/CBS | Valor − desconto − ICMS − PIS − COFINS | Valor − desconto − ICMS |
| CBS | 0,9% | 10,4% |
| IBS | 0,1% (UF) | 0,05% (UF) + 0,05% (município) |
| PIS e COFINS | Calculados | Não saem na nota |
| `vNF` | Sem IBS e CBS | Sem IBS e CBS |
| `vItem` e `vNFTot` | Iguais ao valor sem IBS e CBS | Somam o IBS e a CBS |

O ano é o da data de emissão da nota.

## O que a SEFAZ simulada confere

| `cStat` | Quando acontece |
|---|---|
| 100 | Nota autorizada |
| 204 | A mesma nota foi enviada de novo |
| 213 | O certificado é de outra empresa |
| 225 | O XML não passa no schema (o motivo traz o campo) |
| 252 | A nota não é de homologação |
| 253 e 502 | Chave de acesso inválida ou diferente dos dados da nota |
| 291 e 297 | Certificado vencido ou nota alterada depois de assinada |
| 539 | Já existe nota com este número |
| 564 e 610 | Total dos produtos ou da nota não fecha |
| 598 | Nome do destinatário diferente do texto de homologação |
| 1023, 1024 e 1115 | cClassTrib inexistente, de outro CST, ou grupo IBSCBS ausente |
| 1041, 1069, 1104 e 1150 | Base, IBS ou CBS do item diferentes do calculado |
| 1076, 1085 e 1091 | Totais do IBS e da CBS diferentes da soma dos itens |

Toda resposta sai com `verAplic` `SIMULADO`, o aviso "SEM VALOR FISCAL" e protocolo iniciado em `999`.

## Limites desta versão

- NF-e modelo 55 de venda, emitente no regime normal (CRT 3), pagamento em dinheiro e sem frete.
- ICMS com CST 00 ou 41. Não calcula ST, DIFAL, FCP nem IPI.
- IBS e CBS nos CST calculados localmente (veja o [README](../README.md#o-que-é-calculado-localmente)), sem diferimento e sem Imposto Seletivo.
- Não cancela nem corrige nota. Os mocks desses eventos estão no WireMock.
- A SEFAZ simulada confere as regras básicas da tabela acima. A SEFAZ confere centenas de outras, além do cadastro do emitente.

Para casos fora desta lista, monte a nota com o NFePHP e use só os [grupos do IBS e da CBS](../README.md#grupos-xml-da-nf-enfc-e).

## Testando no Postman

1. Suba a API de exemplo:

   ```bash
   php -S localhost:8090 exemplos/api-emissao.php
   ```

2. No Postman, clique em **Import** e escolha `postman/emissao-nfe.postman_collection.json` e `postman/emissao-local.postman_environment.json`.
3. Selecione o ambiente **Emissão local** e clique em **Run collection**. As requisições rodam em ordem e cada uma tem testes.

| Passo | O que mostra |
|---|---|
| 01 e 02 | SEFAZ em operação e limpeza das notas anteriores |
| 03 a 05 | Emitir, consultar e baixar o XML autorizado |
| 06 | Mesmo número de novo: 539 |
| 07 e 07b | Nota de 2027, com CBS de 10,4% e sem PIS/COFINS |
| 08 | Nota alterada depois de assinada: 297 |
| 09 | CFOP errado: a biblioteca avisa antes de enviar |

A API é um exemplo para a sua máquina: não tem autenticação e não deve ir para um servidor.

Para mudar a coleção, edite `bin/gerar-postman-emissao.php` e rode `php bin/gerar-postman-emissao.php`.
