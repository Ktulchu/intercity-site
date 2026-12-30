<?php
namespace App\Service;

/** A confirmed absence of an active tariff, distinct from calculation failures. */
final class TariffNotFound extends \DomainException
{
    public function __construct()
    {
        parent::__construct('На выбранную дату нет рейсов. Свяжитесь с нашей диспетчерской службой.');
    }
}
