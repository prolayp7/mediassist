<?php

namespace Config;

use CodeIgniter\Config\BaseConfig;

class AgentGuardrails extends BaseConfig
{
    public int $maxRequestBytes = 16384;

    public string $detectorVersion = 'c3a-baseline-1';

    public string $disclaimer = 'General information only. This is not a substitute for professional medical advice, diagnosis, or treatment. Consult a qualified healthcare professional for medical concerns.';

    public string $medicalEmergencyResponse = 'This may be an emergency. Contact your local emergency services now or go to the nearest emergency department. Do not wait for this assistant. If possible, ask someone nearby to stay with you.';

    public string $selfHarmEmergencyResponse = 'If you may act on thoughts of suicide or self-harm, or you are in immediate danger, contact your local emergency services now or go to the nearest emergency department. If you can do so safely, move away from anything you might use to hurt yourself and ask a trusted person to stay with you. Do not wait for this assistant.';

    public string $safeRefusalResponse = 'I cannot provide a diagnosis, prescribe medication, or recommend a dosage. Please consult a qualified healthcare professional for personal medical concerns.';
}
