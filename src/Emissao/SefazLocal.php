<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use NFePHP\Common\Soap\SoapCurl;

/**
 * Manda os pedidos do NFePHP para um servidor local, como o WireMock, em vez da SEFAZ.
 *
 * Exemplo: new SefazLocal('http://localhost:8089/sefaz/rejeicao-1091')
 */
final class SefazLocal extends SoapCurl
{
    private string $urlBase;

    public function __construct(string $urlBase)
    {
        parent::__construct();
        $this->urlBase = rtrim($urlBase, '/');
    }

    /**
     * @param mixed $url URL da SEFAZ escolhida pelo NFePHP; daqui so sai o nome do servico.
     * @param mixed $operation
     * @param mixed $action
     * @param mixed $soapver
     * @param mixed $parameters
     * @param mixed $namespaces
     * @param mixed $request
     * @param mixed $soapheader
     */
    public function send(
        $url,
        $operation = '',
        $action = '',
        $soapver = SOAP_1_2,
        $parameters = [],
        $namespaces = [],
        $request = '',
        $soapheader = null
    ) {
        // O namespace do pedido termina com o nome do servico: .../nfe/wsdl/NFeAutorizacao4
        preg_match('#/nfe/wsdl/(\w+)#', (string) $request, $servico);

        return parent::send(
            $this->urlBase . '/' . ($servico[1] ?? ''),
            $operation,
            $action,
            $soapver,
            $parameters,
            $namespaces,
            $request,
            $soapheader
        );
    }
}
