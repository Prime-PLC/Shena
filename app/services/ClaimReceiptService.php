<?php
/** Transactional receipts bypass the business-message draft review, using the delivery queue. */
class ClaimReceiptService
{
    public static function adminPhones(): array
    {
        $phones = explode(',', getenv('CLAIM_ADMIN_PHONES') ?: '0748585067,0748585071');
        $sms = new SmsService();
        $phones = array_values(array_unique(array_map([$sms, 'formatPhoneNumber'], array_map('trim', $phones))));
        if (count($phones) !== 2) throw new RuntimeException('Configure exactly two distinct CLAIM_ADMIN_PHONES.');
        foreach ($phones as $phone) if (!$sms->validatePhoneNumber($phone)) throw new RuntimeException('Invalid claim admin phone.');
        return $phones;
    }
    public function notify(string $type, int $id): void
    {
        try {
            $db = Database::getInstance();
            $case = (new ClaimEvidenceService())->find($type, $id);
            $member = $db->fetch('SELECT u.phone, u.first_name, m.next_of_kin, m.next_of_kin_phone FROM members m JOIN users u ON u.id = m.user_id WHERE m.id = :id', ['id'=>$case['member_id']]);
            $due = ClaimEvidenceService::deadline($type, $case)->format('d M Y H:i');
            $instruction = $type === 'funeral' ? "Please upload the ID/birth certificate, chief's letter and mortuary invoice by {$due} EAT. You can upload them under Claim Documents in your portal." : "Please upload admission proof on the admission day. If late, call 0748585067 or 0748585071 for guidance.";
            $memberMessage = $type === 'funeral'
                ? 'Dear ' . ($member['first_name'] ?? 'Member') . ", we are sorry for your loss and stand with you during this difficult time. We have received your funeral claim #{$id}. {$instruction}"
                : 'Dear ' . ($member['first_name'] ?? 'Member') . ", we have received your hospital claim #{$id}. {$instruction}";
            $queue = new BulkSmsService();
            $ids = [];
            $connection = $db->getConnection();
            $connection->beginTransaction();
            try {
                $isPrincipalDeath = $type === 'funeral' && ($case['deceased_type'] ?? 'member') === 'member';
                if ($isPrincipalDeath) {
                    // Never text the deceased principal member. Notify the living contacts recorded on the account.
                    $beneficiaries = $db->fetchAll('SELECT full_name, phone_number FROM beneficiaries WHERE member_id = :id AND is_active = 1 AND phone_number IS NOT NULL AND phone_number <> \'\' ORDER BY id', ['id'=>$case['member_id']]);
                    $sms = new SmsService();
                    $seen = [];
                    foreach ($beneficiaries as $beneficiary) {
                        $phone = $sms->formatPhoneNumber($beneficiary['phone_number'] ?? '');
                        if (!$sms->validatePhoneNumber($phone) || isset($seen[$phone])) continue;
                        $seen[$phone] = true;
                        $message = 'Dear ' . ($beneficiary['full_name'] ?: 'Beneficiary') . ', SHENA is sorry for the loss of ' . ($case['deceased_name'] ?? 'your loved one') . '. Funeral claim #' . $id . ' has been received. Our team will guide you through the documents and next steps. Please contact 0748585067 or 0748585071 by ' . $due . ' EAT. We are here to support your family.';
                        $ids = array_merge($ids, $queue->queueQuickSms([['phone'=>$phone]], $message));
                    }
                    $nextOfKinPhone = $sms->formatPhoneNumber($member['next_of_kin_phone'] ?? '');
                    if ($sms->validatePhoneNumber($nextOfKinPhone) && !isset($seen[$nextOfKinPhone])) {
                        $nextOfKinName = trim($member['next_of_kin'] ?? '') ?: 'Next of kin';
                        $message = 'Dear ' . $nextOfKinName . ', SHENA extends its condolences following the passing of ' . ($case['deceased_name'] ?? 'the member') . '. We have opened funeral claim #' . $id . '. Kindly contact our team on 0748585067 or 0748585071 so we can coordinate with you on the required documents and arrangements. We will walk with your family through the process.';
                        $ids = array_merge($ids, $queue->queueQuickSms([['phone'=>$nextOfKinPhone]], $message));
                        $seen[$nextOfKinPhone] = true;
                    }
                    if (!$seen) error_log('Principal-member funeral claim #' . $id . ' has no valid beneficiary or next-of-kin phone; no family SMS sent.');
                } else {
                    $ids = array_merge($ids, $queue->queueQuickSms([['phone'=>$member['phone'] ?? '']], $memberMessage));
                }
                $recipients = array_map(function ($phone) { return ['phone'=>$phone]; }, self::adminPhones());
                $ids = array_merge($ids, $queue->queueQuickSms($recipients, "SHENA: New {$type} claim #{$id} received. Review the application and required documents in the admin portal. Deadline: {$due} EAT."));
                $connection->commit();
            } catch (Throwable $e) { if ($connection->inTransaction()) $connection->rollBack(); throw $e; }
            // Immediate attempt; pending messages remain available to the existing queue worker.
            $queue->processQueueByIds($ids);
        } catch (Throwable $e) {
            error_log('Claim receipt notification failed for ' . $type . '#' . $id . ': ' . $e->getMessage());
            $_SESSION['evidence_message'] = 'Application saved. Receipt notification could not be completed; please contact the office.';
        }
    }
}
