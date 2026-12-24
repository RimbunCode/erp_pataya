import { describe, expect, it, vi } from "vitest";
import { render, waitFor } from "@testing-library/react";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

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
});
