import { useState } from "react";
import { describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

// Isian jumlah alokasi memakai NumberInput sungguhan: nilai uang disimpan dan
// dikirim sebagai string desimal, bukan Number JS (Finance Fase 4, Task 10).

vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: (key) => key }),
}));
vi.mock("@inertiajs/react", () => ({
  usePage: () => ({
    props: { preferences: { default_number_format: "#,###.##" } },
  }),
}));
vi.mock("@/Components/Link", () => ({
  default: ({ href, children }) => <a href={href}>{children}</a>,
}));

import AllocationLines from "./AllocationLines";
import { requestLines } from "./settlement";

const AMOUNT = "finances.paymentAllocation.ui.amount SI-1";
const FILL = "finances.paymentAllocation.ui.fill SI-1";

const invoice = {
  type: "salesInvoice",
  id: "si-1",
  code: "SI-1",
  date: "2026-12-01",
  currency_code: "IDR",
  outstanding: "9876543210987.6543",
  outstanding_base: "9876543210987.6543",
  supported: true,
  requires_payment_amount: false,
};

let lines;
function Harness() {
  const [state, setState] = useState([]);
  lines = state;

  return (
    <AllocationLines documents={[invoice]} lines={state} onChange={setState} />
  );
}

const setup = () => {
  window.route = (name) => `/${name}`;
  render(<Harness />);

  return userEvent.setup();
};

describe("AllocationLines", () => {
  it("menyimpan nilai besar 4 desimal persis, juga sesudah isian ditinggalkan", async () => {
    const user = setup();

    await user.type(screen.getByLabelText(AMOUNT), "1234567890123.4567");
    await user.tab();

    expect(requestLines(lines)).toEqual([
      { id: "si-1", amount: "1234567890123.4567", payment_amount: null },
    ]);
  });

  it("ketikan sesudah isian sempat dilewati Tab tetap tersimpan", async () => {
    const user = setup();
    const input = screen.getByLabelText(AMOUNT);

    await user.click(input);
    await user.tab();
    await user.click(input);
    await user.keyboard("5");
    await user.tab();

    expect(input).toHaveValue("5.00");
    expect(lines[0]?.amount).toBe("5");
  });

  it("Escape sesudah mengetik tidak menimpa string dengan float", async () => {
    const user = setup();

    await user.type(
      screen.getByLabelText(AMOUNT),
      "1234567890123.4567{Escape}",
    );

    expect(lines[0].amount).toBe("1234567890123.4567");
  });

  it("isian jumlah pembayaran juga tersimpan sesudah dilewati Tab", async () => {
    window.route = (name) => `/${name}`;
    const onChange = vi.fn();
    render(
      <AllocationLines
        documents={[{ ...invoice, requires_payment_amount: true }]}
        lines={[{ id: "si-1", amount: "100", payment_amount: null }]}
        onChange={onChange}
      />,
    );
    const user = userEvent.setup();
    const input = screen.getAllByRole("textbox").at(-1);

    await user.click(input);
    await user.tab();
    await user.click(input);
    await user.keyboard("5");

    expect(onChange.mock.lastCall[0][0]).toMatchObject({
      amount: "100",
      payment_amount: "5",
    });
  });

  it("tombol isi memakai sisa dari server apa adanya", async () => {
    const user = setup();

    await user.click(screen.getByRole("button", { name: FILL }));
    await user.click(screen.getByLabelText(AMOUNT));
    await user.tab();

    expect(lines[0].amount).toBe("9876543210987.6543");
  });

  it("tombol isi menampilkan 2 desimal, tetapi isian tetap menerima dan mengirim 4 desimal", async () => {
    const user = userEvent.setup();
    window.route = (name) => `/${name}`;
    let current = [];
    function Whole() {
      const [state, setState] = useState([]);
      current = state;

      return (
        <AllocationLines
          documents={[{ ...invoice, outstanding: "11100" }]}
          lines={state}
          onChange={setState}
        />
      );
    }
    render(<Whole />);

    await user.click(screen.getByRole("button", { name: FILL }));
    expect(screen.getByLabelText(AMOUNT)).toHaveValue("11,100.00");
    expect(current[0].amount).toBe("11100");

    await user.clear(screen.getByLabelText(AMOUNT));
    await user.type(screen.getByLabelText(AMOUNT), "5000.1234");
    await user.tab();

    expect(screen.getByLabelText(AMOUNT)).toHaveValue("5,000.1234");
    expect(requestLines(current)).toEqual([
      { id: "si-1", amount: "5000.1234", payment_amount: null },
    ]);
  });

  it("menampilkan cabang faktur hanya bila daftarnya mencakup lebih dari satu cabang", () => {
    window.route = (name) => `/${name}`;
    const first = { ...invoice, branch_id: "b-1", branch_name: "Cabang Satu" };
    const second = {
      ...invoice,
      id: "si-2",
      code: "SI-2",
      branch_id: "b-2",
      branch_name: "Cabang Dua",
    };
    const { rerender } = render(
      <AllocationLines
        documents={[first, second]}
        lines={[]}
        onChange={() => {}}
      />,
    );

    expect(screen.getByText("Cabang Satu")).toBeInTheDocument();
    expect(screen.getByText("Cabang Dua")).toBeInTheDocument();

    rerender(
      <AllocationLines documents={[first]} lines={[]} onChange={() => {}} />,
    );

    expect(screen.queryByText("Cabang Satu")).not.toBeInTheDocument();
  });

  it("menghapus baris saat isian dikosongkan", async () => {
    const user = setup();

    await user.type(screen.getByLabelText(AMOUNT), "12.5");
    expect(lines[0].amount).toBe("12.5");
    await user.clear(screen.getByLabelText(AMOUNT));
    await user.tab();

    expect(lines).toEqual([]);
  });
});
