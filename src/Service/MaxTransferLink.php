<?php
namespace App\Service;

/** Public link and QR parameters from CRM MaxQrPrintController; no bot API calls. */
final class MaxTransferLink
{
    public const BOT_URL = 'https://max.ru/id442500019095_bot';
    public const QR_API_URL = 'https://api.qrserver.com/v1/create-qr-code/';

    public function qrImageUrl(): string
    {
        return self::QR_API_URL.'?'.http_build_query(['size'=>'900x900','format'=>'png','data'=>self::BOT_URL], '', '&', PHP_QUERY_RFC3986);
    }
}
