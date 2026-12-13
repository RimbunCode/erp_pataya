import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";

import PaymentSummary from "./PaymentSummary";

const stableT = (key) => key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));
vi.mock("./useAmountFormat", () => ({
  default: () => (value) => String(value),
}));

const base = {
  paid: 100,
  allocated: 100,
  unallocated: 0,
  total_realized_fx: 0,
};

describe("PaymentSummary", () => {
  it("tidak merender teks perlakuan saat perlakuan 'none'", () => {
    render(
      <PaymentSummary
        summary={{ ...base, treatment: "none" }}
        errors={[]}
        currency="IDR"
        baseCurrency="IDR"
      />,
    );
    expect(
      screen.queryByText(/summary\.treatment\.none/),
    ).not.toBeInTheDocument();
  });

  it("merender teks perlakuan uang muka", () => {
    render(
      <PaymentSummary
        summary={{ ...base, unallocated: 5, treatment: "advance" }}
        errors={[]}
        currency="IDR"
        baseCurrency="IDR"
      />,
    );
    expect(
      screen.getByText(
        "finances.paymentAllocation.ui.summary.treatment.advance",
      ),
    ).toBeInTheDocument();
  });
});
