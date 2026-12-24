import './common.js';

// The address as this browser knows it: behind a proxy, the server may have
// written another one.
const invitationLink = document.getElementById('invitation-link');
if (invitationLink) {
  invitationLink.value = new URL(invitationLink.dataset.path, window.location.href).href;
}

// Inviting an administrator is confirmed like naming one. The dialog's own
// button submits this same form, and goes through.
const form = document.getElementById('create-user');
const dialog = document.getElementById('confirm-admin');
form.addEventListener('submit', (ev) => {
  if (!form.elements.admin.checked || dialog.contains(ev.submitter)) return;
  ev.preventDefault();
  dialog.showModal();
});
