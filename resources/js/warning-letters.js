const spAmount = document.getElementById('field-deduction_amount');
if (spAmount) {
    const type = document.getElementById('field-type');
    const month = document.getElementById('field-payroll_month');
    const update = () => {
        const warning = type.value && type.value !== 'Surat teguran';
        spAmount.readOnly = type.value === 'Surat teguran';
        if (type.value === 'Surat teguran') { spAmount.value = '0'; month.value = ''; }
        month.disabled = !warning;
        month.required = warning && Number(spAmount.value) > 0;
    };
    type.addEventListener('change', update);
    spAmount.addEventListener('input', update);
    update();
}
