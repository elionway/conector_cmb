<?php

namespace App\Console\Commands;

use App\Support\Erp;
use App\Support\Opencart;
use App\Support\Sexp;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\File;

class UpdateOrderInvoice extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'orders:update:invoice {--capturar= : Envia somente este pedido e salva o XML de informarNF} {--audit-manual : Explicit manual execution during audit mode}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'This command is responsible for get all orders integrated on ERP in Opencart and verify if has invoice.';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        $target = $this->option('capturar');
        if ($this->input->hasParameterOption('--capturar') && (!ctype_digit((string)$target) || strlen((string)$target) > 9 || (int)$target === 0)) {
            $this->error('Use --capturar=NUMERO_DO_PEDIDO.');
            return self::FAILURE;
        }
        if (!app(\App\Services\ConnectorAudit::class)->begin('orders:update:invoice', (bool)$this->option('audit-manual'))) {
            $this->error('Auditoria ativa: execute manualmente com --audit-manual.');
            return 1;
        }
        $filter = ['filter_status' => Opencart::searchStatuses('invoiced_order')];
        $capture = null;
        if ($target !== null) {
            $orders = Opencart::orders($filter, (int)$target);
            if (!$orders) {
                $this->warn('Pedido ausente na lista de faturamento elegível.');
                return self::FAILURE;
            }
            $capture = function (string $xml, string $url, string $contentType) use ($target): void {
                $path = \App\Services\InvoiceRequestCapture::save(storage_path('app/sexp-capturas'), (int)$target, $xml, $url, $contentType);
                $this->info('Captura de informarNF: ' . $path);
            };
        } else {
            $orders = Opencart::orders($filter);
        }

        $failed = false;
        foreach ($orders as $order) {
            if ($invoiced = Erp::find($order['order_id'])) {
                try {
                    Sexp::processInvoicedOrder($order, $invoiced, $capture);
                } catch (\UnexpectedValueException $error) {
                    $this->warn("Pedido {$order['order_id']}: " . $error->getMessage());
                    if ($capture) {
                        return self::FAILURE;
                    }
                    continue;
                } catch (\Throwable $error) {
                    \App\Services\ConnectorAlertReporter::reportSafely($error, 'sexp');
                    $this->error("Pedido {$order['order_id']}: falha na integração com o SEXP. Log SOAP: storage/logs/sexp/{$order['order_id']}.log");
                    $failed = true;
                    continue;
                }

                $this->updateOpencartOrderStatus($order['order_id']);
            } else {
                $this->warn("Pedido {$order['order_id']}: aguardando NF. Nenhum registro na tabela de faturamento do ERP.");
                if ($capture) {
                    return self::FAILURE;
                }
            }
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function updateOpencartOrderStatus(int $orderId)
    {
        $this->log($orderId);

        Opencart::orderHistory($orderId, [
            'order_status_id' => Opencart::updateStatuses('sent_invoiced_to_sexp_order'),
            'comment' => "",
            'notify' => false,
        ]);
    }

    public function log(string $log)
    {
        var_dump($log);

        $log = date("Y-m-d h:i:sa")." - ".$log ;
        $log = $log . PHP_EOL;
        File::append(
            storage_path('/logs/pedidos_faturados_aguardado_no_sexp.log'), $log
       );
    }

}
