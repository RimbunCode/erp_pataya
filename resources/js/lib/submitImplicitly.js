/**
 * Seperti isian bawaan, Enter mengirim form: lewat tombol submit pertama bila ada.
 * @param {HTMLFormElement} form
 */
export default function submitImplicitly(form) {
  const button = Array.from(form.elements).find((el) => el.type === "submit");
  if (button) {
    button.click();
  } else {
    form.requestSubmit();
  }
}
