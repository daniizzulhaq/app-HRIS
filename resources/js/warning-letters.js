const spAmount = document.getElementById('field-deduction_amount');
if (spAmount) {
    const type = document.getElementById('field-type');
    const month = document.getElementById('field-payroll_month');
    const update = () => {
        const teguran = type.value.startsWith('Surat teguran');
        const warning = type.value && !teguran;
        spAmount.readOnly = teguran;
        if (teguran) { spAmount.value = '0'; month.value = ''; }
        month.disabled = !warning;
        month.required = warning && Number(spAmount.value) > 0;
    };
    type.addEventListener('change', update);
    spAmount.addEventListener('input', update);
    update();
}
