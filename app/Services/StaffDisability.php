<?php

namespace App\Services;

/**
 * Disability on a staff record, and the tax exemption certificate that goes with it.
 *
 * When Disability is YES the staff member gives the day their tax exemption certificate expires and the certificate itself is uploaded.
 * When it is NO nothing else is asked for, and a date left over from an earlier YES is cleared.
 *
 * - A new staff member (Add Staff, or the onboarding form they fill in themselves) must give both, and the date cannot be in the past.
 * - An existing staff member who is already YES is not stopped from being saved because the date or the certificate is missing: those
 *   records were made before it was asked. Once a date is on file it cannot be emptied while the answer stays YES.
 * - Changing an existing staff member from NO to YES asks for both, like a new one.
 *
 * Only the answers are kept here: how the exemption changes the tax is decided in payroll, not on the forms.
 */
class StaffDisability
{
    /** The name of the document type the certificate is saved under. */
    public const DOCUMENT_TYPE = 'Disability Tax Exemption Certificate';

    /** The same wording on every form. */
    public const MESSAGES = [
        'disability_exemption_expiry.required' => 'Enter the day the tax exemption certificate expires.',
        'disability_exemption_expiry.date' => 'The tax exemption expiry date is not a valid date.',
        'disability_exemption_expiry.after_or_equal' => 'The tax exemption certificate has already expired. Enter the date it expires, which cannot be in the past.',
        'documents.disability.required' => 'Upload the tax exemption certificate.',
    ];

    public const ATTRIBUTES = [
        'disability_exemption_expiry' => 'tax exemption expiry date',
        'documents.disability' => 'tax exemption certificate',
    ];

    /** Whether an answer means YES (the answer is kept as YES or NO, and older records may hold any capitals). */
    public static function isYes(?string $disability): bool
    {
        return strtoupper(trim((string) $disability)) === 'YES';
    }

    /**
     * The validation rules for the expiry date and the certificate, for the answer given.
     *
     * @param  bool  $newStaff           a staff member being added (or the onboarding form), not one being edited
     * @param  bool  $wasYes             the answer already on the record being edited
     * @param  bool  $hadDate            the record being edited already has an expiry date
     * @param  bool  $certificateOnHand  a certificate is already held for this form: on the record, sent with onboarding or kept with a draft
     * @return array<string, array<int, string>>
     */
    public function rules(?string $disability, bool $newStaff = true, bool $wasYes = false, bool $hadDate = false, bool $certificateOnHand = false): array
    {
        $file = ['file', 'mimes:pdf,png,jpg,jpeg', 'max:5120'];

        if (!self::isYes($disability)) {
            // Not asked for: whatever came with the form is ignored (see clearIfNotYes)
            return ['disability_exemption_expiry' => ['nullable', 'date'], 'documents.disability' => array_merge(['nullable'], $file)];
        }

        $asNew = $newStaff || !$wasYes;

        return [
            // A certificate that has already run out gives no exemption, so it cannot be entered as a new one
            'disability_exemption_expiry' => $asNew
                ? ['required', 'date', 'after_or_equal:today']
                : [$hadDate ? 'required' : 'nullable', 'date'],
            'documents.disability' => array_merge([$asNew && !$certificateOnHand ? 'required' : 'nullable'], $file),
        ];
    }

    /** The values to save: a date only means something while the answer is YES. */
    public function clearIfNotYes(array $validated): array
    {
        if (!self::isYes($validated['disability'] ?? null)) {
            $validated['disability_exemption_expiry'] = null;
        }

        return $validated;
    }
}
