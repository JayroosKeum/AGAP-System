document.addEventListener('DOMContentLoaded', () => {
    const dialog = document.getElementById('landingAccessDialog');
    if (!dialog) return;

    let opener = null;
    document.querySelectorAll('[data-access-open]').forEach((button) => {
        button.addEventListener('click', () => {
            if (dialog.open) return;
            opener = button;
            dialog.showModal();
            document.body.classList.add('landing-access-open');
        });
    });

    dialog.querySelector('[data-access-close]').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => {
        const bounds = dialog.getBoundingClientRect();
        if (event.target === dialog && (
            event.clientX < bounds.left || event.clientX > bounds.right ||
            event.clientY < bounds.top || event.clientY > bounds.bottom
        )) dialog.close();
    });
    dialog.addEventListener('close', () => {
        document.body.classList.remove('landing-access-open');
        opener?.focus();
    });
});
