<?php

declare(strict_types=1);

namespace App;

use DOMDocument;
use DOMXPath;
use RuntimeException;

final class InvoiceSatStatus
{
    public function lookup(array $documentData, bool $paymentComplement = false): string
    {
        $uuid = strtoupper(trim((string) $documentData['uuid']));
        $issuer = strtoupper(trim((string) $documentData['issuer_rfc']));
        $receiver = strtoupper(trim((string) $documentData['receiver_rfc']));
        if (!preg_match('/^[0-9A-F]{8}(?:-[0-9A-F]{4}){3}-[0-9A-F]{12}$/D', $uuid)
            || $issuer === '' || $receiver === '') {
            throw new RuntimeException('El CFDI no tiene los datos necesarios para consultar al SAT.');
        }

        $expression = http_build_query([
            'id' => $uuid, 're' => $issuer, 'rr' => $receiver,
            'tt' => $paymentComplement ? '0.00' : number_format((float) $documentData['total'], 6, '.', ''),
            'fe' => substr(trim((string) $documentData['sello_cfd']), -8),
        ], '', '&', PHP_QUERY_RFC3986);
        $query = htmlspecialchars('?' . $expression, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $soap = '<?xml version="1.0" encoding="UTF-8"?>'
            . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
            . '<Consulta xmlns="http://tempuri.org/"><expresionImpresa>' . $query . '</expresionImpresa></Consulta>'
            . '</s:Body></s:Envelope>';
        $request = curl_init('https://consultaqr.facturaelectronica.sat.gob.mx/ConsultaCFDIService.svc');
        if ($request === false) {
            throw new RuntimeException('No fue posible iniciar la consulta al SAT.');
        }
        try {
            curl_setopt_array($request, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $soap,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: text/xml; charset=UTF-8',
                    'SOAPAction: http://tempuri.org/IConsultaCFDIService/Consulta',
                    'Accept: text/xml',
                ],
            ]);
            $xml = curl_exec($request);
            if (!is_string($xml) || curl_getinfo($request, CURLINFO_RESPONSE_CODE) !== 200) {
                throw new RuntimeException('El SAT no respondió a la consulta de estado.');
            }
        } finally {
            curl_close($request);
        }

        $document = new DOMDocument();
        if ($xml === '' || !$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new RuntimeException('El SAT devolvió una respuesta inválida.');
        }
        $xpath = new DOMXPath($document);
        $state = trim((string) $xpath->evaluate('string(//*[local-name()="ConsultaResult"]/*[local-name()="Estado"])'));
        if ($state === '') {
            throw new RuntimeException('El SAT no devolvió el estado del CFDI.');
        }
        return $state;
    }
}
