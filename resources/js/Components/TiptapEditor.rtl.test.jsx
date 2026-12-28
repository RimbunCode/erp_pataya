import { describe, expect, it, vi } from "vitest";
import { fireEvent, render, waitFor } from "@testing-library/react";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

vi.mock("@/lib/gooeyToast", () => ({ gooeyToast: { error: vi.fn() } }));

import { gooeyToast } from "@/lib/gooeyToast";
import TiptapEditor from "./TiptapEditor";

describe("TiptapEditor", () => {
  it("tidak mengirim perubahan saat dimuat atau saat status hanya-baca berganti", async () => {
    const onValueChange = vi.fn();
    const { container, rerender } = render(
      <TiptapEditor value={null} onValueChange={onValueChange} />,
    );
    const editable = () =>
      container.querySelector(".ProseMirror")?.getAttribute("contenteditable");
    await waitFor(() => expect(editable()).toBe("true"));

    rerender(
      <TiptapEditor value={null} onValueChange={onValueChange} readOnly />,
    );
    await waitFor(() => expect(editable()).toBe("false"));
    expect(onValueChange).not.toHaveBeenCalled();
  });

  it("menolak tempelan bergambar dari luar aplikasi", async () => {
    const onValueChange = vi.fn();
    const { container } = render(
      <TiptapEditor value={null} onValueChange={onValueChange} />,
    );
    await waitFor(() =>
      expect(container.querySelector(".ProseMirror")).not.toBeNull(),
    );

    fireEvent.paste(container.querySelector(".ProseMirror"), {
      clipboardData: {
        getData: (type) =>
          type === "text/html"
            ? '<p>x</p><img src="https://luar.test/a.png">'
            : "",
        files: [],
        types: ["text/html"],
      },
    });

    expect(gooeyToast.error).toHaveBeenCalledWith(
      "core.upload_file.external_image",
    );
    expect(container.querySelector("img[src]")).toBeNull();
    expect(onValueChange).not.toHaveBeenCalled();
  });
});
