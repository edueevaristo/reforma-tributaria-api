<?php

declare(strict_types=1);

namespace DuNf\ReformaTributaria\Emissao;

use DuNf\ReformaTributaria\Excecao\DadoInvalidoException;
use NFePHP\Common\Certificate;

/**
 * Certificado digital de mentira, para testar a emissao sem comprar um certificado A1.
 *
 * Ele assina o XML com criptografia de verdade, mas nao e da ICP-Brasil: so a SefazSimulada aceita.
 * A SEFAZ recusa este certificado, inclusive no ambiente de homologacao.
 */
final class CertificadoTeste
{
    /** OID da ICP-Brasil que guarda o CNPJ do titular; e dele que o NFePHP le o CNPJ. */
    private const OID_CNPJ = '2.16.76.1.3.3';

    private const VALIDADE_DIAS = 365;

    public static function gerar(string $cnpj): Certificate
    {
        $senha = bin2hex(random_bytes(8));

        return Certificate::readPfx(self::gerarPfx($cnpj, $senha), $senha);
    }

    /**
     * Conteudo de um arquivo .pfx, para usar em outro emissor.
     */
    public static function gerarPfx(string $cnpj, string $senha): string
    {
        if (preg_match('/^[A-Z0-9]{12}\d{2}$/', $cnpj) !== 1) {
            throw new DadoInvalidoException('CNPJ deve ter 14 posicoes, sem pontuacao: ' . $cnpj);
        }

        $configuracao = (string) tempnam(sys_get_temp_dir(), 'dunf');
        file_put_contents($configuracao, implode("\n", [
            '[req]',
            'distinguished_name = titular',
            '[titular]',
            '[extensoes]',
            'keyUsage = digitalSignature, nonRepudiation, keyEncipherment',
            'extendedKeyUsage = clientAuth',
            'subjectAltName = otherName:' . self::OID_CNPJ . ';PRINTABLESTRING:' . $cnpj,
        ]));

        try {
            return self::exportar($cnpj, $senha, [
                'config' => $configuracao,
                'digest_alg' => 'sha256',
                'private_key_bits' => 2048,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'x509_extensions' => 'extensoes',
            ]);
        } finally {
            unlink($configuracao);
        }
    }

    /**
     * @param array<string, mixed> $opcoes
     */
    private static function exportar(string $cnpj, string $senha, array $opcoes): string
    {
        $titular = [
            'organizationName' => 'CERTIFICADO DE TESTE - SEM VALOR',
            'commonName' => 'TESTE SIMULADO:' . $cnpj,
        ];
        $pfx = '';
        $chave = openssl_pkey_new($opcoes);
        $pedido = $chave === false ? false : openssl_csr_new($titular, $chave, $opcoes);
        $certificado = $pedido === false || $pedido === true
            ? false
            : openssl_csr_sign($pedido, null, $chave, self::VALIDADE_DIAS, $opcoes, random_int(1, PHP_INT_MAX));

        if ($certificado === false || !openssl_pkcs12_export($certificado, $pfx, $chave, $senha)) {
            throw new \RuntimeException('O OpenSSL nao gerou o certificado de teste: ' . openssl_error_string());
        }

        return $pfx;
    }
}
