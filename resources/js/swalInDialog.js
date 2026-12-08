import Swal from 'sweetalert2';

/**
 * Show SweetAlert pop-ups above an open form.
 *
 * Components/Modal.vue is a native <dialog> opened with showModal(), which the
 * browser draws in its "top layer": above every other element whatever its
 * z-index, with the rest of the page inert. A SweetAlert pop-up is appended to
 * <body>, so one fired while a form is open sat behind the form, invisible and
 * unclickable ("Move to bin" looked as if it did nothing).
 *
 * So while a dialog is open, the pop-up is put inside it instead. Pages keep
 * calling Swal.fire() as they always have.
 */
const fire = Swal.fire;

Swal.fire = function (...args) {
    const open = [...document.querySelectorAll('dialog[open]')].pop();

    // Constructed directly: calling .fire() on the mixin would come back here.
    return open ? new (Swal.mixin({ target: open }))(...args) : fire.apply(this, args);
};
