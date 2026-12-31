<?php

namespace App\Models;

use CodeIgniter\Model;

class PaymentModel extends Model
{
    protected $table            = 'payments';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;

    protected $allowedFields = [
        'appointment_id',
        'provider',
        'stripe_payment_intent_id',
        'idempotency_key',
        'amount_minor',
        'currency',
        'status',
        'failure_code',
        'failure_message',
        'stripe_refund_id',
        'refund_amount_minor',
        'paid_at',
        'refund_requested_at',
        'refunded_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    public const STATUS_PENDING                 = 'pending';
    public const STATUS_REQUIRES_PAYMENT_METHOD  = 'requires_payment_method';
    public const STATUS_REQUIRES_ACTION          = 'requires_action';
    public const STATUS_PROCESSING               = 'processing';
    public const STATUS_SUCCEEDED                = 'succeeded';
    public const STATUS_FAILED                   = 'failed';
    public const STATUS_CANCELLED                = 'cancelled';
    public const STATUS_REFUND_PENDING            = 'refund_pending';
    public const STATUS_REFUND_FAILED             = 'refund_failed';
    public const STATUS_REFUNDED                  = 'refunded';
}
