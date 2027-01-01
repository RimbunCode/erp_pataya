import { create } from "zustand";

// Item menu ikut hilang saat menunya tertutup, jadi pembukanya adalah tombol menu itu.
const findOpener = () => {
  const active = document.activeElement;
  const menu = active?.closest('[role="menu"]');
  return (
    document.getElementById(menu?.getAttribute("aria-labelledby")) ?? active
  );
};

const useDeleteModal = create((set) => ({
  isOpen: false,
  route: null,
  id: null,
  opener: null,
  deleteItem(route, id, attributes = {}) {
    // Dialognya tanpa trigger Radix, jadi pembukanya dicatat untuk mengembalikan fokus.
    set({
      isOpen: true,
      route,
      id,
      attributes,
      opener: findOpener(),
    });
  },
  close: () => set({ isOpen: false, route: null, id: null }),
}));

export default useDeleteModal;
