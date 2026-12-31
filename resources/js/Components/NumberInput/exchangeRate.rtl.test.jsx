import { render, waitFor } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@inertiajs/react", () => ({
  usePage: () => ({ props: { preferences: { default_currency_id: "idr" } } }),
}));
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));
vi.mock("@/lib/gooeyToast", () => ({
  gooeyToast: {
    promise: (promise, options) => promise.then(options.success, options.error),
  },
}));
const fetchCompanyRate = vi.fn();
const fetchExchangeRate = vi.fn();
vi.mock("./fetchExchangeRate", () => ({
  fetchCompanyRate: (...args) => fetchCompanyRate(...args),
  fetchExchangeRate: (...args) => fetchExchangeRate(...args),
}));
vi.mock("./getCurrencyConfig", () => ({
  getCurrencyConfig: () => Promise.resolve(null),
}));

import NumberInput from "./index";
import { TooltipProvider } from "@/Components/ui/tooltip";

const view = (date, onExchangeRate) => (
  <TooltipProvider>
    <NumberInput
      currencyCode="USD"
      enableExchangeRate
      exchangeRateDate={date}
      onExchangeRate={onExchangeRate}
    />
  </TooltipProvider>
);

describe("NumberInput kurs dokumen (V-17)", () => {
  beforeEach(() => {
    // Fetch kurs dimatikan pada MODE "test"; test ini justru menguji jalur itu.
    vi.stubEnv("MODE", "development");
  });
  afterEach(() => {
    vi.unstubAllEnvs();
    vi.clearAllMocks();
  });

  it("mengirim tanggal dokumen dan mengambil ulang saat harinya berubah", async () => {
    fetchCompanyRate.mockImplementation((_currency, date) =>
      Promise.resolve({ rate: date === "2026-01-02" ? 16000 : 16500 }),
    );
    const onExchangeRate = vi.fn();
    const { rerender } = render(
      view(new Date(2026, 0, 2, 0, 30), onExchangeRate),
    );
    await waitFor(() =>
      expect(onExchangeRate).toHaveBeenLastCalledWith({ rate: 16000 }),
    );
    expect(fetchCompanyRate).toHaveBeenLastCalledWith("USD", "2026-01-02");

    // Jam berubah, hari sama: tidak diambil ulang.
    rerender(view(new Date(2026, 0, 2, 17, 0), onExchangeRate));
    expect(fetchCompanyRate).toHaveBeenCalledTimes(1);

    rerender(view(new Date(2026, 0, 5), onExchangeRate));
    await waitFor(() =>
      expect(onExchangeRate).toHaveBeenLastCalledWith({ rate: 16500 }),
    );
    expect(fetchCompanyRate).toHaveBeenLastCalledWith("USD", "2026-01-05");
    expect(fetchExchangeRate).not.toHaveBeenCalled();
  });

  it("cadangan Frankfurter memakai tanggal dokumen yang sama", async () => {
    fetchCompanyRate.mockResolvedValue(null);
    fetchExchangeRate.mockResolvedValue({ rate: 1 });
    render(view(new Date(2026, 0, 2), vi.fn()));

    await waitFor(() =>
      expect(fetchExchangeRate).toHaveBeenCalledWith("USD", {
        quote: "idr",
        date: "2026-01-02",
      }),
    );
  });

  it("mengabaikan jawaban tanggal lama yang datang belakangan", async () => {
    let resolveOld;
    fetchCompanyRate
      .mockImplementationOnce(
        () => new Promise((resolve) => (resolveOld = resolve)),
      )
      .mockResolvedValueOnce({ rate: 16500 });
    const onExchangeRate = vi.fn();
    const { rerender } = render(view(new Date(2026, 0, 2), onExchangeRate));
    rerender(view(new Date(2026, 0, 5), onExchangeRate));
    await waitFor(() => expect(onExchangeRate).toHaveBeenCalledTimes(1));
    resolveOld({ rate: 1 });
    await new Promise((resolve) => setTimeout(resolve));

    expect(onExchangeRate).toHaveBeenCalledTimes(1);
    expect(onExchangeRate).toHaveBeenLastCalledWith({ rate: 16500 });
  });

  it("tidak menimpa kurs tersimpan saat dibuka; mengambil ulang saat tanggal diganti (W7-3)", async () => {
    fetchCompanyRate.mockResolvedValue({ rate: 16000 });
    const onExchangeRate = vi.fn();
    const saved = (date) => (
      <TooltipProvider>
        <NumberInput
          currencyCode="USD"
          enableExchangeRate
          value={16250.5}
          exchangeRateDate={date}
          onExchangeRate={onExchangeRate}
        />
      </TooltipProvider>
    );
    const { rerender } = render(saved(new Date(2026, 0, 2)));
    expect(fetchCompanyRate).not.toHaveBeenCalled();

    rerender(saved(new Date(2026, 0, 5)));
    await waitFor(() => expect(onExchangeRate).toHaveBeenCalledTimes(1));
  });
});
