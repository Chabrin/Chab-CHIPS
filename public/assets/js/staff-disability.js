// The tax exemption details under the Disability box on the staff forms (resources/views/staff/partials/disability-fields.blade.php).
// - YES: the expiry date and the certificate are shown and asked for.
// - NO or nothing chosen: they are hidden and not required.
// On Edit Staff a record that is already YES without them can still be saved, so they are only marked required there when the record
// is being changed to YES or already has a date. The server applies the same rules (App\Services\StaffDisability); this only saves
// HR a failed save.
(function (root) {
    'use strict';

    function isYes(answer) {
        return String(answer || '').trim().toUpperCase() === 'YES';
    }

    // What the form asks for, for the answer chosen.
    //   options.attribute  'required' (Add Staff, onboarding) or 'data-required' (Edit Staff)
    //   options.storedYes  Edit Staff: the record already says YES
    //   options.hadDate    Edit Staff: the record already has an expiry date
    //   options.hasFile    a certificate is already held (on the record, from onboarding or kept with a draft)
    function rulesFor(answer, options) {
        var o = options || {};
        var yes = isYes(answer);
        var edit = o.attribute === 'data-required';
        return {
            show: yes,
            dateRequired: yes && (edit ? (!o.storedYes || !!o.hadDate) : true),
            fileRequired: yes && !o.hasFile && (edit ? !o.storedYes : true)
        };
    }

    // The red star beside the label
    function setStar(doc, el, on) {
        if (!el) return;
        var label = doc.querySelector('label[for="' + el.id + '"]');
        if (!label) return;
        var star = label.querySelector('.js-required-star');
        if (on && !star) {
            star = doc.createElement('span');
            star.className = 'text-danger js-required-star';
            star.textContent = ' *';
            label.appendChild(star);
        } else if (!on && star) {
            star.remove();
        }
    }

    // Mark the date required the way its form does: the required attribute (Add Staff) or data-required (Edit Staff)
    function setRequired(doc, el, on, attribute) {
        if (!el) return;
        if (attribute === 'required') {
            el.required = !!on;
        } else if (on) {
            el.setAttribute('data-required', 'true');
        } else {
            el.removeAttribute('data-required');
            if (el.classList) el.classList.remove('is-invalid');
        }
        setStar(doc, el, on);
    }

    function attach(doc) {
        var answer = doc.getElementById('disability');
        var box = doc.getElementById('disabilityFields');
        if (!answer || !box) return null;
        var options = {
            attribute: box.getAttribute('data-required-attribute') || 'required',
            storedYes: box.getAttribute('data-stored-yes') === '1',
            hadDate: box.getAttribute('data-had-date') === '1',
            hasFile: box.getAttribute('data-has-file') === '1'
        };
        var date = doc.getElementById('disability_exemption_expiry');
        var file = doc.getElementById('disability_certificate');

        function apply() {
            var rules = rulesFor(answer.value, options);
            box.classList.toggle('d-none', !rules.show);
            setRequired(doc, date, rules.dateRequired, options.attribute);
            // A file box can only be required on the forms that use the required attribute; on Edit Staff the star only tells HR it is needed
            if (options.attribute === 'required') {
                if (file) file.required = rules.fileRequired;
                setStar(doc, file, rules.fileRequired);
            } else {
                setStar(doc, file, rules.fileRequired);
            }
        }

        answer.addEventListener('change', apply);
        answer.addEventListener('input', apply);
        apply(); // what is already on the form (a saved record, a draft, a rejected form) is shown as it is

        return { apply: apply };
    }

    root.StaffDisabilityFields = { isYes: isYes, rulesFor: rulesFor, attach: attach };

    if (root.document) {
        if (root.document.readyState === 'loading') {
            root.document.addEventListener('DOMContentLoaded', function () { attach(root.document); });
        } else {
            attach(root.document);
        }
    }
})(typeof window !== 'undefined' ? window : this);
