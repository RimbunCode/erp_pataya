import { beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";

vi.mock("axios", () => ({
  default: { get: () => new Promise(() => {}) },
}));

window.route = (name) => name;

import FolderItem from "./FolderItem";
import { LibraryContext } from "./hooks";

describe("FolderItem saat mencari", () => {
  beforeEach(() => vi.clearAllMocks());

  it("menaruh hasil di dalam foldernya masing-masing", () => {
    const resultSearch = [
      { id: "f1", name: "Kontrak", mime_type: "folder", parent_id: null },
      {
        id: "a",
        fullname: "logo-a.png",
        mime_type: "image/png",
        parent_id: null,
      },
      {
        id: "b",
        fullname: "logo-b.png",
        mime_type: "image/png",
        parent_id: "f1",
      },
    ];
    render(
      <LibraryContext.Provider
        value={{
          search: "logo",
          resultSearch,
          checklistFile: new Map(),
          setChecklistFile: vi.fn(),
        }}
      >
        <FolderItem isRoot />
      </LibraryContext.Provider>,
    );

    expect(screen.getAllByText("logo-a.png")).toHaveLength(1);
    expect(screen.getAllByText("logo-b.png")).toHaveLength(1);
    expect(screen.queryByText("No files found")).not.toBeInTheDocument();
  });
});
