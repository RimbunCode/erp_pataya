import { describe, expect, it, vi } from "vitest";
import { render } from "@testing-library/react";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));

vi.mock("@inertiajs/react", () => ({
  usePage: () => ({ props: {} }),
}));

import { SafeHtml } from "./GroupLabel";

describe("SafeHtml", () => {
  it("hanya menampilkan tag dan atribut editor teks", () => {
    const { container } = render(
      <SafeHtml
        html={'<p data-x="1">Halo <strong>tim</strong></p><svg></svg>'}
      />,
    );

    expect(container.firstChild.innerHTML).toBe(
      "<p>Halo <strong>tim</strong></p>",
    );
  });
});
