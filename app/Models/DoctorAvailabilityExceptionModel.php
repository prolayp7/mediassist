<?php

namespace App\Models;

use CodeIgniter\Model;

class DoctorAvailabilityExceptionModel extends Model
{
    protected $table            = 'doctor_availability_exceptions';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';

    protected $protectFields = true;

    protected $allowedFields = [
        'doctor_profile_id',
        'exception_date',
        'exception_type',
        'start_time',
        'end_time',
        'reason',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Get all exceptions for a doctor on a specific date.
     */
    public function findByDoctorAndDate(
        int $doctorProfileId,
        string $date
    ): array {
        return $this
            ->where('doctor_profile_id', $doctorProfileId)
            ->where('exception_date', $date)
            ->orderBy('start_time', 'ASC')
            ->findAll();
    }

    /**
     * Get exceptions within a date range.
     */
    public function findByDoctorAndDateRange(
        int $doctorProfileId,
        string $startDate,
        string $endDate
    ): array {
        return $this
            ->where('doctor_profile_id', $doctorProfileId)
            ->where('exception_date >=', $startDate)
            ->where('exception_date <=', $endDate)
            ->orderBy('exception_date', 'ASC')
            ->orderBy('start_time', 'ASC')
            ->findAll();
    }
}