import { useState } from "react";
import { cleanup, render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";
import { afterEach, describe, expect, it, vi } from "vitest";

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));
vi.mock("@inertiajs/react", () => ({
  usePage: () => ({
    props: { preferences: { default_number_format: "#.###,##" } },
  }),
}));
vi.mock("@/Components/FormInput", () => ({
  default: ({ children }) => <div>{children}</div>,
}));
vi.mock("@/Components/Link", () => ({ default: () => null }));
import PaymentRateField from "./PaymentRateField";
import { TooltipProvider } from "@/Components/ui/tooltip";

let latest;
function Harness({ initial = {}, revaluationAsOf }) {
  const [data, setState] = useState({ currency: { code: "USD" }, ...initial });
  latest = data;
  const setData = (key, value) =>
    setState((previous) =>
      typeof key === "function" ? key(previous) : { ...previous, [key]: value },
    );

  return (
    <TooltipProvider>
      <PaymentRateField
        data={data}
        setData={setData}
        rate={{ master_rate: "16500.50000000" }}
        revaluationAsOf={revaluationAsOf}
        settings={{ canOverrideRate: true, rateWarningPercent: 2 }}
      />
    </TooltipProvider>
  );
}

const input = () =>
  screen.getByRole("textbox", {
    name: "finances.paymentEntry.columns.exchange_rate",
  });
const warning = "finances.paymentAllocation.ui.rate.far_from_master";

describe("PaymentRateField override (V-30, V-37)", () => {
  afterEach(cleanup);

  it("menandai override dan memperingatkan kurs yang jauh dari master", async () => {
    const user = userEvent.setup({ delay: null });
    render(<Harness />);
    expect(latest.exchange_rate_overridden).toBeFalsy();

    await user.click(
      screen.getByText("finances.paymentAllocation.ui.rate.override"),
    );
    expect(latest.exchange_rate_overridden).toBe(true);

    // Format id: "1.5" terbaca 1,5 (spec number-input) -> peringatan, bukan diam-diam.
    await user.type(input(), "1.5");
    expect(latest.exchange_rate).toBe(1.5);
    expect(screen.getByText(warning)).toBeInTheDocument();

    await user.clear(input());
    await user.type(input(), "16600");
    expect(screen.queryByText(warning)).not.toBeInTheDocument();

    await user.click(
      screen.getByText("finances.paymentAllocation.ui.rate.override"),
    );
    expect(latest.exchange_rate_overridden).toBe(false);
  });

  it("meneruskan tanda minus supaya server menolaknya", async () => {
    const user = userEvent.setup({ delay: null });
    render(<Harness />);
    await user.click(
      screen.getByText("finances.paymentAllocation.ui.rate.override"),
    );
    await user.type(input(), "-1");

    expect(latest.exchange_rate).toBe(-1);
  });

  it("alasan tersimpan saja (kurs tersirat) tidak menuntut kurs", () => {
    render(
      <Harness initial={{ exchange_rate_override_reason: "Kurs bank" }} />,
    );

    expect(latest.exchange_rate_overridden).toBeFalsy();
  });

  it("memperingatkan revaluasi yang sudah diposting (V-21)", () => {
    render(<Harness revaluationAsOf="2026-12-31" />);

    expect(
      screen.getByText("finances.paymentAllocation.ui.rate.before_revaluation"),
    ).toBeInTheDocument();
  });
});
