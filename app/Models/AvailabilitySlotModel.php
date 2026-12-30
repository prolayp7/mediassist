<?php

namespace App\Models;

use CodeIgniter\Model;

class AvailabilitySlotModel extends Model
{
    protected $table            = 'availability_slots';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $protectFields    = true;

    protected $allowedFields = [
        'doctor_profile_id',
        'starts_at_utc',
        'ends_at_utc',
        'timezone',
        'status',
        'hold_expires_at',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    public const STATUS_AVAILABLE = 'available';
    public const STATUS_HELD      = 'held';
    public const STATUS_BOOKED    = 'booked';
    public const STATUS_BLOCKED   = 'blocked';
}
