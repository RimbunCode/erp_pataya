import { describe, expect, it } from "vitest";
import { buildDndAccessibility } from "./dndAccessibility";

const idMessages = {
  "core.common.dnd.instructions": "Tekan Spasi untuk mengangkat item.",
  "core.common.dnd.item_position": "item ke-:position",
  "core.common.dnd.item_generic": "item",
  "core.common.dnd.position": "posisi ke-:position",
  "core.common.dnd.picked_up": "Mengangkat :item.",
  "core.common.dnd.moved_over": "Menggeser :item ke :target.",
  "core.common.dnd.moved_no_target": ":item tidak lagi berada di area tujuan.",
  "core.common.dnd.dropped_over": "Meletakkan :item di :target.",
  "core.common.dnd.dropped_no_target": "Meletakkan :item.",
  "core.common.dnd.cancelled": "Penggeseran dibatalkan. :item dikembalikan.",
};

const t = (key, params = {}) =>
  Object.entries(params).reduce(
    (text, [name, value]) => text.replaceAll(`:${name}`, String(value)),
    idMessages[key] ?? key,
  );

describe("buildDndAccessibility", () => {
  it("mengisi screenReaderInstructions dan pengumuman dari terjemahan dengan nama item", () => {
    const labels = { "01ulid-a": "Kolom Nama", "01ulid-b": "Kolom Tanggal" };
    const a11y = buildDndAccessibility(t, {
      getItemLabel: (item) => labels[item?.id],
    });

    expect(a11y.screenReaderInstructions.draggable).toBe(
      "Tekan Spasi untuk mengangkat item.",
    );
    expect(a11y.announcements.onDragStart({ active: { id: "01ulid-a" } })).toBe(
      "Mengangkat Kolom Nama.",
    );
    expect(
      a11y.announcements.onDragOver({
        active: { id: "01ulid-a" },
        over: { id: "01ulid-b" },
      }),
    ).toBe("Menggeser Kolom Nama ke Kolom Tanggal.");
    expect(
      a11y.announcements.onDragEnd({
        active: { id: "01ulid-a" },
        over: { id: "01ulid-b" },
      }),
    ).toBe("Meletakkan Kolom Nama di Kolom Tanggal.");
    expect(
      a11y.announcements.onDragCancel({ active: { id: "01ulid-a" } }),
    ).toBe("Penggeseran dibatalkan. Kolom Nama dikembalikan.");
  });

  it("memakai posisi 1-based bila nama item tidak tersedia dan tidak membocorkan id acak", () => {
    const a11y = buildDndAccessibility(t);
    const active = {
      id: "01jrandomulid00000000000001",
      data: { current: { sortable: { index: 0 } } },
    };
    const over = {
      id: "01jrandomulid00000000000003",
      data: { current: { sortable: { index: 2 } } },
    };

    const startMsg = a11y.announcements.onDragStart({ active });
    const overMsg = a11y.announcements.onDragOver({ active, over });
    const endMsg = a11y.announcements.onDragEnd({ active, over });

    expect(startMsg).toBe("Mengangkat item ke-1.");
    expect(overMsg).toBe("Menggeser item ke-1 ke posisi ke-3.");
    expect(endMsg).toBe("Meletakkan item ke-1 di posisi ke-3.");
    expect(startMsg).not.toContain("01jrandomulid");
    expect(overMsg).not.toContain("01jrandomulid");
    expect(endMsg).not.toContain("01jrandomulid");
  });

  it("menyebut posisi, bukan nama sendiri, saat daftar berurut ulang langsung ketika digeser", () => {
    const a11y = buildDndAccessibility(t, { getItemLabel: () => "Kuantitas" });
    const active = {
      id: "quantity",
      data: { current: { sortable: { index: 2 } } },
    };

    expect(a11y.announcements.onDragOver({ active, over: active })).toBe(
      "Menggeser Kuantitas ke posisi ke-3.",
    );
    expect(a11y.announcements.onDragEnd({ active, over: active })).toBe(
      "Meletakkan Kuantitas di posisi ke-3.",
    );
  });

  it("memakai teks generik saat nama maupun posisi tidak ada serta saat dilepas di luar area target", () => {
    const a11y = buildDndAccessibility(t);
    const active = { id: "local-999" };

    expect(a11y.announcements.onDragStart({ active })).toBe("Mengangkat item.");
    expect(a11y.announcements.onDragOver({ active, over: null })).toBe(
      "item tidak lagi berada di area tujuan.",
    );
    expect(a11y.announcements.onDragEnd({ active, over: null })).toBe(
      "Meletakkan item.",
    );
    expect(a11y.announcements.onDragEnd({ active, over: null })).not.toContain(
      "local-999",
    );
  });
});
