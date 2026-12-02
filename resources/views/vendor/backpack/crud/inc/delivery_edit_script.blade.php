{{-- Opens and saves the "Edit delivery" popup. Included by every page that can show it (Orders, Dashboard,
     customer page). The page needs a #orderSummaryModal with a .modal-content, SweetAlert2 and the CSRF meta tag. --}}
<script>
    (function () {
        const modalContent = () => document.querySelector('#orderSummaryModal .modal-content');

        document.addEventListener('click', function (e) {
            const button = e.target.closest('.edit-delivery-btn');
            if (!button) return;

            modalContent().innerHTML = '<div class="text-center p-5"><div class="spinner-border text-primary"></div></div>';
            bootstrap.Modal.getOrCreateInstance(document.getElementById('orderSummaryModal')).show();

            fetch(`/admin/orders/recurring/${button.dataset.id}/edit-delivery`, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' } })
                .then(res => {
                    if (!res.ok) throw new Error('HTTP ' + res.status);
                    return res.text();
                })
                .then(html => { modalContent().innerHTML = html; })
                .catch(() => { modalContent().innerHTML = '<div class="p-4 text-center text-danger">Failed to load the delivery.</div>'; });
        });

        // Update asks whether the change is for this delivery only or for it and all later ones.
        document.addEventListener('click', function (e) {
            if (!e.target.closest('#save-delivery-btn')) return;

            const form = document.getElementById('delivery-edit-form');
            if (!form.reportValidity()) return;

            const data = Object.fromEntries(new FormData(form).entries());
            const dateChanged = data.delivery_date !== form.dataset.originalDate;

            Swal.fire({
                title: 'Apply this change to...',
                html: dateChanged
                    ? 'A new date always applies to <b>this delivery only</b>. The other changes can apply to just this delivery, or to it and every later one.'
                    : 'Just this delivery, or this one and every later delivery of the standing order? Past and invoiced deliveries are never changed.',
                icon: 'question',
                showDenyButton: true,
                showCancelButton: true,
                confirmButtonText: 'Just this delivery',
                denyButtonText: 'This and all future deliveries',
                cancelButtonText: 'Cancel',
                confirmButtonColor: '#2563eb',
                denyButtonColor: '#0f766e',
            }).then(choice => {
                if (choice.isDismissed) return;
                const scope = choice.isConfirmed ? 'this' : 'future';

                fetch(form.dataset.url, {
                    method: 'PUT',
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                    },
                    body: JSON.stringify(Object.assign({}, data, { scope: scope })),
                })
                    .then(res => res.json())
                    .then(json => {
                        if (json.success) {
                            Swal.fire('Saved', json.message, 'success').then(() => window.location.reload());
                        } else {
                            const first = json.errors ? Object.values(json.errors)[0][0] : null;
                            Swal.fire('Not saved', first || json.message || 'The delivery could not be saved.', 'error');
                        }
                    })
                    .catch(() => Swal.fire('Error', 'The delivery could not be saved. Please try again.', 'error'));
            });
        });
    })();
</script>
