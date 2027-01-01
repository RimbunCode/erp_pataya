/**
 * Filter lookup ItemVariant: hanya varian aktif, sama dengan `App\Rules\ActiveItemVariant` di server. `is_disabled` kosong
 * pada varian berarti mengikuti barang induknya. Nilai yang sudah tersimpan di baris tetap tampil.
 */
export const ACTIVE_VARIANT_FILTER = Object.freeze({
  and: {
    or: {
      is_disabled: false,
      and: { is_disabled: { "!set": true }, "item.is_disabled": false },
    },
  },
});
