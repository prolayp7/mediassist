<?php

namespace App\Models;

use CodeIgniter\Model;

class DoctorWeeklyAvailabilityModel extends Model
{
    protected $table            = 'doctor_weekly_availability';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';

    protected $protectFields = true;

    protected $allowedFields = [
        'doctor_profile_id',
        'day_of_week',
        'start_time',
        'end_time',
        'effective_from',
        'effective_until',
        'is_active',
    ];

    protected $useTimestamps = true;
    protected $dateFormat    = 'datetime';
    protected $createdField  = 'created_at';
    protected $updatedField  = 'updated_at';

    /**
     * Get active weekly schedules for a doctor.
     */
    public function findActiveByDoctorProfileId(
        int $doctorProfileId
    ): array {
        return $this
            ->where('doctor_profile_id', $doctorProfileId)
            ->where('is_active', 1)
            ->orderBy('day_of_week', 'ASC')
            ->orderBy('start_time', 'ASC')
            ->findAll();
    }

    /**
     * Get active schedules for a doctor on a specific weekday.
     *
     * Day convention:
     * 0 = Sunday, 1 = Monday, ..., 6 = Saturday.
     */
    public function findActiveByDoctorAndDay(
        int $doctorProfileId,
        int $dayOfWeek
    ): array {
        return $this
            ->where('doctor_profile_id', $doctorProfileId)
            ->where('day_of_week', $dayOfWeek)
            ->where('is_active', 1)
            ->orderBy('start_time', 'ASC')
            ->findAll();
    }

    /**
     * Get schedules applicable on a particular date.
     */
    public function findApplicableByDoctorAndDate(
        int $doctorProfileId,
        int $dayOfWeek,
        string $date
    ): array {
        return $this
            ->where('doctor_profile_id', $doctorProfileId)
            ->where('day_of_week', $dayOfWeek)
            ->where('is_active', 1)
            ->groupStart()
                ->where('effective_from', null)
                ->orWhere('effective_from <=', $date)
            ->groupEnd()
            ->groupStart()
                ->where('effective_until', null)
                ->orWhere('effective_until >=', $date)
            ->groupEnd()
            ->orderBy('start_time', 'ASC')
            ->findAll();
    }
}