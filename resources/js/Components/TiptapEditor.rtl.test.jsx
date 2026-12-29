import { describe, expect, it, vi } from "vitest";
import { fireEvent, render, waitFor } from "@testing-library/react";
import axios from "axios";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

vi.mock("@/lib/gooeyToast", () => ({
  gooeyToast: { error: vi.fn(), success: vi.fn() },
}));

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

  it("mengunggah gambar sebagai lampiran dan menyisipkan alamat balasannya", async () => {
    // Harus lewat axios (membawa CSRF); `fetch` polos ditolak server dengan 419.
    const post = vi
      .spyOn(axios, "post")
      .mockResolvedValueOnce({ data: { url: "/files/01abc/preview" } })
      .mockRejectedValueOnce({
        response: { status: 422, data: { message: "terlalu besar" } },
      });
    const onValueChange = vi.fn();
    const { container } = render(
      <TiptapEditor
        value={null}
        onValueChange={onValueChange}
        imageUploadUrl="/tickets/1/file"
      />,
    );
    const input = await waitFor(() => {
      const found = container.querySelector('input[type="file"]');
      expect(found).not.toBeNull();
      return found;
    });
    const file = new File(["x"], "layar.png", { type: "image/png" });

    fireEvent.change(input, { target: { files: [file] } });
    await waitFor(() =>
      expect(container.querySelector("img")?.getAttribute("src")).toBe(
        "/files/01abc/preview",
      ),
    );
    const [url, body] = post.mock.calls[0];
    expect(url).toBe("/tickets/1/file");
    expect(body.get("files[0]").name).toBe("layar.png");
    expect(body.get("name[0]")).toBe("layar.png");
    expect(body.get("isPublic[0]")).toBe("false");

    fireEvent.change(input, { target: { files: [file] } });
    await waitFor(() =>
      expect(gooeyToast.error).toHaveBeenCalledWith("terlalu besar"),
    );
    post.mockRestore();
  });
});
