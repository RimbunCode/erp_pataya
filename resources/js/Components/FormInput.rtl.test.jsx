import { render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));
vi.mock("@/Pages/Core/FormPage", () => ({ useFormPageMeta: () => null }));
vi.mock("@/Hooks/useCanUpdate", () => ({ default: () => true }));

import FormInput from "./FormInput";

const renderInput = (errors) =>
  render(
    <FormInput name="asset" label="Aset" errors={errors}>
      <input />
    </FormInput>,
  );

describe("FormInput", () => {
  it("menampilkan pesan server berkunci `asset.id` di bawah isian `asset`", () => {
    renderInput({ "asset.id": "Jadwal sudah ada" });

    expect(screen.getByText("Jadwal sudah ada")).toBeInTheDocument();
  });

  it("kunci yang sama persis didahulukan, kunci isian lain diabaikan", () => {
    renderInput({ "asset.id": "Kedua", asset: "Pertama", "asset_id.id": "X" });

    expect(screen.getByText("Pertama")).toBeInTheDocument();
    expect(screen.queryByText("Kedua")).toBeNull();
    expect(screen.queryByText("X")).toBeNull();
  });
});
