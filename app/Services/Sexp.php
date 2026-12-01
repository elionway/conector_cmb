<?php

namespace App\Services;

use App\Exceptions\SexpWriteFailure;
use App\Models\Faturado;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;
use LaLit\Array2XML;
use LaLit\XML2Array;
use \Exception;
use Carbon\Carbon;
use Illuminate\Support\Str;


class Sexp {
    public const WSDL = 'http://192.168.250.75/sexp-ws/SexpWS?wsdl';

    private ?array $address_settings = [];

    public function __construct()
    {
        $this->address_settings = config('connector.main_address');
    }

    private function createOrder(array $order)
    {

        $order_prepared = $this->formatOrderDataToSexp($order);

        $params = $this->parseCreateOrderParams($order_prepared);
        self::logSendSexp('CREATE PACOTE: '.$order['order_id']);

        $this->execute($params);

    }

    public function orderHasTrackingNumber(int $order_id): bool
    {

        
        try {
            $order = $this->getOrder($order_id);
            
            if (!app(ConnectorAudit::class)->enabled()) {
                $this->logDebug("order: ".print_r($order, true));
            }

            
            if (!empty($order['status']['codigo'])){
               
                if($order['status']['codigo'] == '3' || $order['status']['codigo'] == '5'){
                  //  dd($order['status']);
                  //var_dump("IF order['status']['codigo']".$order['status']['codigo']);
                    return  true;
                } 
              //  dd($order);
             // var_dump("ELSE order['status']['codigo']".$order['status']['codigo']);
                return false;
                
            }elseif (!empty($order['error'])){
            //    dd($order['error']);
                Opencart::orderHistory($order_id, [
                    'order_status_id' => Opencart::updateStatuses('with_error_item_data'),
                    'comment' => $order,
                    'notify' => false,
                ]);
            }      

        } catch (\Throwable $th) {
                \App\Services\ConnectorAlertReporter::reportSafely($th, 'sexp');
            return false;
        }
         
    }

    private function orderQuery(int $order_id): array
    {
        return $this->parseSearchOrderParams([
            'chaveUnica' => 'ECMB' . str_pad($order_id, 9, '0', STR_PAD_LEFT),
            'codigoProduto' => '803479',
        ]);
    }

    public function inspectOrder(int $order_id): Response
    {
        $params = $this->orderQuery($order_id);
        return app(ConnectorAudit::class)->operation(
            'sexp.query',
            fn () => $this->sendSoap($params),
            ['order_id' => $order_id]
        );
    }

    public function getOrder(int $order_id): array
    {
        $order = $this->execute($this->orderQuery($order_id));
       
        $response = $this->renderOrderFromRequest($order);
        app(ConnectorAudit::class)->record('sexp.status_received', [
            'order_id'=>$order_id, 'status_code'=>$response['status']['codigo'] ?? null,
            'error'=>!empty($response['error']), 'tracking_present'=>!empty($response['numeroPostagem']),
        ]);
        //dd($response);
        return $response;
    }

    public function processInvoicedOrder(array $order, Faturado $invoice, ?callable $capture = null): void
    {
        $invoiceData = $this->invoiceData($order, $invoice);

        ShippingCarrier::fromOrder($order);
        $this->ensureOrderExists($order);

        $this->sendInvoicedOrder($order, $invoiceData, $capture);
    }

    public function updateInvoicedOrder(array $order, Faturado $invoice): void
    {
        $this->sendInvoicedOrder($order, $this->invoiceData($order, $invoice));
    }

    private function ensureOrderExists(array $order): void
    {
        $response = $this->getOrder((int)$order['order_id']);

        if (empty($response['error'])) {
            return;
        }

        if (!$this->isMissingOrderResponse($response)) {
            throw new \RuntimeException('Falha ao confirmar a existência da remessa no SEXP.');
        }

        $this->createOrder($order);
    }

    private function sendInvoicedOrder(array $order, array $invoiceData, ?callable $capture = null): void
    {
        $order_id = $order['order_id'];

        $params = $this->parseUpdateOrderParams($order, $invoiceData);
        
        try{
            $this->execute($params, $capture);
            self::logSendSexp('UPDATE: '.$order_id);
        }catch (\Throwable $th) {
            self::logSendSexp('FALHA NO UPDATE: ' . $order_id . ' operacao=informarNF ' . SexpWriteFailure::describe($th));
            \App\Services\ConnectorAlertReporter::reportSafely($th, 'sexp');
            throw $th;
        }
    }

    private function parseUpdateOrderParams(array $order, array $invoiceData): array
    {
        $order_id = $order['order_id'];

        return [
            'soapenv:Envelope' => [
                '@attributes' => [
                    'xmlns:soapenv' => 'http://schemas.xmlsoap.org/soap/envelope/',
                    'xmlns:ws' => 'http://ws.sexpwebservice.cmb.gov.br/',
                ],
                'soapenv:Body' => [
                    'ws:informarNF' => [
                        'chaveUnica' => 'ECMB' . str_pad($order_id, 9, '0', STR_PAD_LEFT),
                        'codigoProduto' => '803479',
                        'notaFiscal' => $invoiceData,
                    ],
                ],
            ],
        ];
    }

    private function invoiceData(array $order, Faturado $invoice): array
    {
        $keyField = (string)config('connector.invoice_fields.key', 'CHAVE_NFE');
        $protocolField = (string)config('connector.invoice_fields.protocol', 'PROTOCOLO_NFE');
        $key = trim((string)($invoice->getAttribute($keyField) ?? $invoice->getAttribute('CHAVENFE')));
        $protocol = trim((string)($invoice->getAttribute($protocolField) ?? $invoice->getAttribute('PROTOCOLO')));
        $issued = trim((string)$invoice['EMISSAO']);
        $date = preg_match('/^[0-9]{8}$/D', $issued) ? \DateTimeImmutable::createFromFormat('!Ymd', $issued) : false;
        $number = trim((string)$invoice['NOTA']);
        $series = trim((string)$invoice['SERIE']);
        $total = $order['total'] ?? null;
        $problems = [];
        if (!ctype_digit($number) || (int)$number === 0) {
            $problems[] = $number === '' ? 'número da NF ausente' : 'número da NF deve ser inteiro positivo';
        }
        if (!ctype_digit($series)) {
            $problems[] = $series === '' ? 'série ausente' : 'série deve conter apenas dígitos';
        }
        if (!$date || $date->format('Ymd') !== $issued) {
            $problems[] = $issued === '' ? 'data de emissão ausente' : 'data de emissão inválida (AAAAMMDD)';
        }
        if (!preg_match('/^[0-9]{44}$/D', $key)) {
            $problems[] = $key === '' ? 'chave da NF-e ausente' : 'chave da NF-e deve ter 44 dígitos';
        }
        if (!ctype_digit($protocol)) {
            $problems[] = $protocol === '' ? 'protocolo ausente' : 'protocolo deve conter apenas dígitos';
        }
        if (!is_numeric($total)) {
            $problems[] = $total === null || $total === '' ? 'total do pedido ausente no OpenCart' : 'total do pedido inválido no OpenCart';
        }
        if ($problems) {
            $label = ctype_digit($number) && (int)$number > 0 ? 'NF ' . $number . ' encontrada' : 'Registro de faturamento encontrado';
            $lines = [$label . '. Envio ao SEXP pendente: ' . implode('; ', $problems) . '.'];
            foreach (['Número da NF' => $number, 'Série' => $series, 'Emissão (ERP)' => $issued,
                'Chave NF-e' => $key, 'Protocolo' => $protocol, 'Total (OpenCart)' => $total] as $field => $value) {
                if ($value === null || $value === '') {
                    $display = '(ausente)';
                } else {
                    $display = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
                }
                $lines[] = '  ' . $field . ': ' . $display;
            }
            throw new \UnexpectedValueException(implode("\n", $lines));
        }

        return [
            'chaveNfe' => $key,
            'data' => $date->format('Y-m-d\TH:i:s'),
            'numero' => (int)$number,
            'protocoloNfe' => $protocol,
            'serie' => (int)$series,
            'valor' => (float)$order['total'],
        ];
    }

    public function isMissingOrderResponse(array $response): bool
    {
        $text = json_encode($response, JSON_UNESCAPED_UNICODE);

        if (!is_string($text)) {
            return false;
        }

        return stripos($text, 'Remessa não encontrada') !== false
            || stripos($text, 'Remessa nÃ£o encontrada') !== false
            || stripos($text, 'Remessa nĂ£o encontrada') !== false;
    }

    private function renderOrderFromRequest(array $response): array
    {
       // dd($response);
        
        if(!empty($response['soap:Envelope']['soap:Body']['ns2:consultarRemessaResponse']['informacoesRemessa'])){
            return $response['soap:Envelope']['soap:Body']['ns2:consultarRemessaResponse']['informacoesRemessa'];
        }

        return ['error' => $response];
    }

    public function addressSettings(): array
    {
        return $this->address_settings;
    }

    private function parseSearchOrderParams(array $params): array
    {
        $params = [
            'soapenv:Envelope' => [
                '@attributes' => [
                    'xmlns:soapenv' => 'http://schemas.xmlsoap.org/soap/envelope/',
                    'xmlns:ws' => 'http://ws.sexpwebservice.cmb.gov.br/',
                ],
                'soapenv:Body' => [
                    'ws:consultarRemessa' => $params,
                ],
            ],
        ];

        return $params;
    }

    private function parseCreateOrderParams(array $params): array
    {
        $params = [
            'soapenv:Envelope' => [
                '@attributes' => [
                    'xmlns:soapenv' => 'http://schemas.xmlsoap.org/soap/envelope/',
                    'xmlns:ws' => 'http://ws.sexpwebservice.cmb.gov.br/',
                ],
                'soapenv:Body' => [
                    'ws:incluirRemessa' => [
                        'remessa' => $params,
                    ],
                ],
            ],
        ];

        return $params;
    }

    private function execute(array $params, ?callable $capture = null)
    {
        $body = $params['soapenv:Envelope']['soapenv:Body'] ?? [];
        $action = array_key_first($body);
        $steps = ['ws:consultarRemessa'=>'sexp.query', 'ws:incluirRemessa'=>'sexp.create', 'ws:informarNF'=>'sexp.invoice'];
        $step = $steps[$action] ?? 'sexp.unknown';
        $key = $body[$action]['chaveUnica'] ?? $body[$action]['remessa']['chaveUnica'] ?? '';
        $fields = preg_match('/^ECMB([0-9]{9})$/D', $key, $match) ? ['order_id'=>(int)$match[1]] : [];
        return app(ConnectorAudit::class)->operation($step, fn () => $this->executeTransport($params, $capture), $fields);
    }

    private function executeTransport(array $params, ?callable $capture = null)
    {
        $response = $this->sendSoap($params, $capture);
        $action = array_key_first($params['soapenv:Envelope']['soapenv:Body']);
        if ($action !== 'ws:consultarRemessa') {
            SexpWriteFailure::check($response, substr($action, 3) . 'Response');
        }
        return XML2Array::createArray($response->body());
    }

    private function sendSoap(array $params, ?callable $capture = null): Response
    {
        $body = $params['soapenv:Envelope']['soapenv:Body'];
        $action = array_key_first($body);
        $key = $body[$action]['chaveUnica'] ?? $body[$action]['remessa']['chaveUnica'];
        $context = ['tentativa' => bin2hex(random_bytes(8)), 'operacao' => $action];
        $dir = storage_path('logs/sexp');
        $params = $this->createXmlFromArray($params);

        $url = self::WSDL;

        $contentType = 'text/xml';
        if ($capture !== null) {
            $capture($params, $url, $contentType);
        }

        SexpExchangeLog::append($dir, $key, $context + ['evento' => 'envio', 'metodo' => 'POST', 'url' => $url,
            'content_type' => $contentType, 'xml' => SexpExchangeLog::protect($params)]);
        try {
            $request = Http::withHeaders([
                'Content-Type' => 'text/xml;charset=UTF-8',
                'Accept-Encoding' => 'gzip, deflate',
            ])->withBody($params, $contentType)->post($url);
        } catch (\Throwable $error) {
            $this->logSoapResult($dir, $key, $context + ['evento' => 'erro_transporte', 'tipo' => get_class($error),
                'mensagem' => SexpExchangeLog::protect($error->getMessage())]);
            throw $error;
        }
        $this->logSoapResult($dir, $key, $context + ['evento' => 'resposta', 'http' => $request->status(),
            'corpo' => SexpExchangeLog::protect($request->body())]);

        app(ConnectorAudit::class)->record('sexp.http_received', ['http_status'=>$request->status()]);
        return $request;
    }

    private function logSoapResult(string $dir, string $key, array $event): void
    {
        try {
            SexpExchangeLog::append($dir, $key, $event);
        } catch (\Throwable $error) {
            // A remote write may have succeeded. A disk error must not trigger a resend.
            error_log('Falha ao gravar resultado SOAP da tentativa ' . $event['tentativa']);
        }
    }

    private function createXmlFromArray(array $params): string
    {
        $xml = Array2XML::createXML('RootNode', $params)->saveXml();

        return str_replace(['<RootNode>', '</RootNode>'], ['', ''], $xml);
    }

    private function address(): array
    {
        $address = Sexp::addressSettings();

        return [
            'bairro' => $address['neighborhood'],
            'cep' => $address['postcode'],
            'cidade' => $address['city'],
            'complemento' => '',
            'numero' => $address['number'],
            'rua' => $address['address'],
            'uf' => $address['state_code'],
        ];
    }

    private function formatOrderDataToSexp(array $order): array
    {
        $package = ShippingPackage::packageType($order);

        return [
            'altura'          => number_format((float)$package['height'], 3, '.', ''),
            'chaveUnica'      => 'ECMB' . str_pad($order['order_id'], 9, '0', STR_PAD_LEFT),
            'codigoCliente'   => 1,
            'codigoProduto'   => '803479',
            'comprimento'     => number_format((float)$package['length'], 3, '.', ''),
            'enderecoDevolucao' => $this->address(),
            'enderecoPrincipal' => [
                'bairro'      => Erp::prepareDistrict($order),                
                'cep'         => Erp::preparePostcode($order),
                'cidade'      => Erp::prepareCity($order),
                'complemento' => Erp::prepareAddressComplement($order),
                'numero'      => (string)Erp::prepareAddressNumber($order),
                'rua'         => Erp::prepareAddressStreet($order),
                'uf'          => Erp::prepareState($order),
            ],
            'idServico'       => ShippingCarrier::sexpServiceId($order),
            'largura'         => number_format((float)$package['width'] , 3, '.', ''),
            'nomeCliente'     => Erp::prepareFullname($order),
            'peso'            => number_format(ShippingPackage::totalWeight($order, $package['weight']), 3, '.', ''),
            'quantidade'      => $this->totalProductQuantities($order['products']),
            'responsavelRecebimento' => ShippingRecipient::fromOrder($order),
            'tipoEmbalagem'   => 'CAIXA/PACOTE',
            'valor'           => $order['total'],
        ];
    }


    private function totalProductQuantities(array $products): int
    {
        $quantity = 0;

        foreach ($products as $product) {
            $quantity += $product['quantity'];
        }

        return $quantity;
    }

    public static function logSendSexp(string $log)
    {
        //var_dump($log);

        $log = date("Y-m-d h:i:sa")." - ".$log ;
        $log = $log . PHP_EOL;
        File::append(
            storage_path('/logs/send_sexp.log'), $log
       );
    }
    public static function logDebug(string $log)
    {

        $log = date("Y-m-d h:i:sa")." - ".$log ;
        $log = $log . PHP_EOL;
        File::append(
            storage_path('/logs/logDebug.log'), $log
       );
    }

}
