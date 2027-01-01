import { create } from "zustand";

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
      opener: document.activeElement,
    });
  },
  close: () => set({ isOpen: false, route: null, id: null }),
}));

export default useDeleteModal;
