import { describe, expect, it, vi } from "vitest";
import axios from "axios";
import loadOrderPaymentSchedules from "./loadOrderPaymentSchedules";

vi.mock("axios", () => ({ default: { post: vi.fn() } }));

describe("loadOrderPaymentSchedules", () => {
  it("menyaring menurut pesanan dan hanya menyalin kolom termin", async () => {
    vi.stubGlobal("route", () => "/model");
    axios.post.mockResolvedValue({
      data: { data: [{ id: "x", invoice_portion: 100, paid_amount: 5 }] },
    });

    const [row] = await loadOrderPaymentSchedules("order-1");

    expect(axios.post.mock.calls[0][1].filters).toEqual({
      payment_scheduleable_id: "order-1",
    });
    expect(axios.post.mock.calls[0][1].order).toBe("due_date:asc");
    expect(row.invoice_portion).toBe(100);
    expect(row).not.toHaveProperty("id");
    expect(row).not.toHaveProperty("paid_amount");
  });
});
