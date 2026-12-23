import React, { useState } from "react";
import { describe, expect, it, vi } from "vitest";
import { act, fireEvent, render } from "@testing-library/react";
import Show from "./Show";

// T-ASSET-19: FormTable ASLI, supaya kontrak `setData(kolom, nilai)` ikut diuji.
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));
vi.mock("@inertiajs/react", () => ({
  usePage: () => ({
    props: { preferences: { default_number_format: "#,###.##" } },
  }),
}));
let latest;
vi.mock("@/Pages/Core/FormPage", () => ({
  useFormPage: () => {
    const [data, setDataState] = useState({});
    latest = data;
    return {
      data,
      setData: (key, value) =>
        setDataState((prev) => ({ ...prev, [key]: value })),
    };
  },
  useFormPageMeta: () => null,
  FormPageContent: ({ children }) => <div>{children}</div>,
  FormChildren: ({ children }) => <div>{children}</div>,
}));
vi.mock("@/Components/FormInput", () => ({
  default: ({ children }) => <div>{children}</div>,
}));
vi.mock("@/Hooks/useCanUpdate", () => ({ default: () => true }));
vi.mock("@/Hooks/use-mobile", () => ({ useIsMobile: () => false }));
vi.mock("@/Components/ui/tooltip", () => ({
  Tooltip: ({ children }) => <>{children}</>,
  TooltipTrigger: ({ children }) => <>{children}</>,
  TooltipContent: () => null,
}));
vi.mock("@/Pages/Asset/Assets/AssetLinkModel", () => ({ default: () => null }));
vi.mock("@/Pages/Asset/MaintenanceTeams/AssetMaintenanceTeamLinkModel", () => ({
  default: () => null,
}));
vi.mock("@/Pages/Users/ManageUsers/UserLinkModel", () => ({
  default: () => null,
}));
vi.mock("@/Components/Link", () => ({ default: () => null }));
vi.mock("@/Components/DatetimePicker", () => ({ default: () => null }));

const wait = () => act(() => new Promise((r) => setTimeout(r, 100)));

describe("Asset Maintenances: baris tugas bisa diisi", () => {
  it("nama tugas, jenis, dan periode tersimpan ke data form", async () => {
    window.route = () => "/x";
    const { container } = render(<Show />);
    const first = (name) => container.querySelector(`[name="${name}"]`);

    fireEvent.change(first("task_name"), { target: { value: "Ganti oli" } });
    await wait();
    fireEvent.change(first("maintenance_type"), {
      target: { value: "preventive" },
    });
    await wait();
    fireEvent.change(first("periodicity"), { target: { value: "30" } });
    await wait();

    expect(first("task_name").value).toBe("Ganti oli");
    expect(latest.tasks[0]).toMatchObject({
      task_name: "Ganti oli",
      maintenance_type: "preventive",
      periodicity: 30,
    });
  });

  it("input yang sedang diketik tidak diganti sesudah huruf pertama", async () => {
    window.route = () => "/x";
    const { container } = render(<Show />);
    const input = container.querySelector('[name="task_name"]');

    fireEvent.change(input, { target: { value: "G" } });
    await wait();

    expect(container.querySelector('[name="task_name"]')).toBe(input);
  });
});
