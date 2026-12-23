<?php
namespace Budgetcontrol\Sync\Service;

/** The bank consent is no longer usable: the user must connect the account again. */
final class BankOutOfSyncException extends \RuntimeException
{
    public function __construct() { parent::__construct('Bank consent expired; reconnect', 409); }
}
