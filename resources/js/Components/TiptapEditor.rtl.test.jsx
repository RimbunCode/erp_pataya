import { describe, expect, it, vi } from "vitest";
import { fireEvent, render, waitFor } from "@testing-library/react";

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
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce({
        status: 200,
        json: async () => ({ url: "/files/01abc/preview" }),
      })
      .mockResolvedValueOnce({
        status: 422,
        json: async () => ({ message: "terlalu besar" }),
      });
    vi.stubGlobal("fetch", fetchMock);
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
    const [url, options] = fetchMock.mock.calls[0];
    expect(url).toBe("/tickets/1/file");
    expect(options.headers.Accept).toBe("application/json");
    expect(options.body.get("files[0]").name).toBe("layar.png");
    expect(options.body.get("name[0]")).toBe("layar.png");
    expect(options.body.get("isPublic[0]")).toBe("false");

    fireEvent.change(input, { target: { files: [file] } });
    await waitFor(() =>
      expect(gooeyToast.error).toHaveBeenCalledWith("terlalu besar"),
    );
    vi.unstubAllGlobals();
  });
});
