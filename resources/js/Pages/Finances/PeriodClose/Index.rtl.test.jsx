import { useState } from "react";
import { describe, expect, it, vi, beforeEach } from "vitest";
import { act, render, screen, waitFor, within } from "@testing-library/react";
import userEvent from "@testing-library/user-event";

const stableT = (key, vars) =>
  vars && typeof vars === "object" ? `${key}|${JSON.stringify(vars)}` : key;
vi.mock("laravel-react-i18n", () => ({
  useLaravelReactI18n: () => ({ t: stableT }),
}));

const routerGetMock = vi.fn();
const routerPostMock = vi.fn();
const formSubmitMock = vi.fn();
let pageErrors = {};
let formErrors = {};
const routerOnMock = vi.fn(() => () => {});
vi.mock("@inertiajs/react", () => ({
  Head: ({ title }) => <title>{title}</title>,
  router: {
    get: (...args) => routerGetMock(...args),
    post: (...args) => routerPostMock(...args),
    on: (...args) => routerOnMock(...args),
  },
  usePage: () => ({ props: { errors: pageErrors } }),
  // Form sungguhan secara fungsi: data berubah lewat setData, dan pengiriman mencatat rute beserta datanya.
  useForm: (initial) => {
    const [data, setData] = useState(initial);
    const submit = (method) => (url, options) =>
      formSubmitMock(method, url, data, options);

    return {
      data,
      setData: (key, value) =>
        setData((current) => ({ ...current, [key]: value })),
      reset: vi.fn(),
      put: submit("put"),
      post: submit("post"),
      errors: formErrors,
      processing: false,
    };
  },
}));

vi.mock("@/Layouts/AppLayout", () => ({
  default: ({ children }) => <div data-testid="app-layout">{children}</div>,
}));

vi.mock("@/Components/Link", () => ({
  default: ({ children, href, ...rest }) => (
    <a href={href} {...rest}>
      {children}
    </a>
  ),
}));

window.route = (name, params) =>
  params !== undefined ? `${name}/${params}` : name;

import Index from "./Index";

const years = [
  {
    id: "y26",
    name: "2026",
    periods: [
      {
        id: "p1",
        name: "2026-01",
        start_date: "2026-01-01",
        end_date: "2026-01-31",
        status: "hard_closed",
      },
      {
        id: "p2",
        name: "2026-02",
        start_date: "2026-02-01",
        end_date: "2026-02-28",
        status: "open",
      },
      {
        id: "p3",
        name: "2026-03",
        start_date: "2026-03-01",
        end_date: "2026-03-31",
        status: "soft_closed",
      },
    ],
  },
];

const item = (overrides = {}) => ({
  check_key: "posting_queue",
  name: "Antrean posting",
  severity: "blocking",
  status: "pass",
  message: "Tidak ada posting GL yang masih pending atau gagal.",
  overridden: false,
  override_reason: null,
  overridden_by: null,
  details: {},
  links: [],
  hint: null,
  ...overrides,
});

const warning = (overrides = {}) =>
  item({
    check_key: "pending_documents",
    name: "Dokumen belum disetujui",
    severity: "warning",
    status: "warn",
    message: "3 dokumen belum disetujui.",
    ...overrides,
  });

const selectedPeriod = (overrides = {}) => ({
  id: "p2",
  name: "2026-02",
  start_date: "2026-02-01",
  end_date: "2026-02-28",
  status: "open",
  gate: { kind: "soft", ready: true, problem: null },
  run: {
    id: "run1",
    status: "warn",
    started_at: "2026-03-01T01:00:00Z",
    finished_at: "2026-03-01T01:00:05Z",
    stale: false,
    triggered_by: "Rina",
    items: [item(), warning()],
  },
  transitions: [],
  ...overrides,
});

const allowAll = {
  canRunChecks: true,
  canSoftClose: true,
  canHardClose: true,
  canReopen: true,
  canOverride: true,
  enforceFiscalPeriod: true,
};

const renderPage = (props = {}) =>
  render(
    <Index
      fiscalYears={years}
      selected={selectedPeriod()}
      {...allowAll}
      {...props}
    />,
  );

describe("Finances PeriodClose Index", () => {
  beforeEach(() => {
    vi.clearAllMocks();
    pageErrors = {};
    formErrors = {};
  });

  it("menampilkan banner penegakan nonaktif dengan tautan ke Periode Fiskal", () => {
    renderPage({ enforceFiscalPeriod: false });

    const banner = screen.getByTestId("enforcement-banner");
    expect(banner).toHaveTextContent(
      "finances.periodClose.banner.enforcement_title",
    );
    expect(within(banner).getByRole("link")).toHaveAttribute(
      "href",
      "fiscalPeriods.index",
    );
  });

  it("tanpa banner bila penegakan aktif", () => {
    renderPage({ enforceFiscalPeriod: true });

    expect(screen.queryByTestId("enforcement-banner")).toBeNull();
  });

  it("keadaan kosong tanpa tahun fiskal", () => {
    render(<Index fiscalYears={[]} selected={null} {...allowAll} />);

    expect(screen.getByTestId("empty-state")).toHaveTextContent(
      "finances.periodClose.periods.empty",
    );
  });

  it("daftar periode dengan status dan penanda periode terpilih", () => {
    renderPage();

    const rows = screen.getAllByTestId("period-row");
    expect(rows).toHaveLength(3);
    expect(rows[0]).toHaveTextContent(
      "finances.fiscalPeriod.columns.status.options.hard_closed",
    );
    expect(rows[1]).toHaveAttribute("aria-current", "true");
    expect(rows[0]).not.toHaveAttribute("aria-current");
  });

  it("memilih periode meminta halaman dengan id periode itu", async () => {
    const user = userEvent.setup();
    renderPage();

    await user.click(
      screen.getByRole("button", {
        name: 'finances.periodClose.periods.select|{"period":"2026-03"}',
      }),
    );

    expect(routerGetMock).toHaveBeenCalledTimes(1);
    expect(routerGetMock.mock.calls[0][0]).toBe("periodClose.index");
    expect(routerGetMock.mock.calls[0][1]).toEqual({ period: "p3" });
  });

  it("tanpa periode terpilih: petunjuk memilih periode", () => {
    renderPage({ selected: null });

    expect(
      screen.getByText("finances.periodClose.periods.none"),
    ).toBeInTheDocument();
    expect(screen.queryByTestId("actions")).toBeNull();
  });

  it("jalankan pemeriksaan: POST ke rute pemeriksaan periode terpilih", async () => {
    const user = userEvent.setup();
    renderPage();

    await user.click(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.run_checks",
      }),
    );

    expect(routerPostMock).toHaveBeenCalledTimes(1);
    expect(routerPostMock.mock.calls[0][0]).toBe("periodClose.runChecks/p2");
  });

  it("tombol Jalankan Pemeriksaan tersembunyi tanpa izin close_period", () => {
    renderPage({ canRunChecks: false });

    expect(
      screen.queryByRole("button", {
        name: "finances.periodClose.actions.run_checks",
      }),
    ).toBeNull();
  });

  it("periode terbuka: Soft Close aktif bila gerbang siap, lalu dialog mengirim PUT softClose", async () => {
    const user = userEvent.setup();
    renderPage();

    await user.click(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.soft_close",
      }),
    );
    await user.click(
      await screen.findByRole("button", {
        name: "finances.periodClose.dialogs.soft_close.confirm",
      }),
    );

    expect(formSubmitMock).toHaveBeenCalledTimes(1);
    expect(formSubmitMock.mock.calls[0][0]).toBe("put");
    expect(formSubmitMock.mock.calls[0][1]).toBe("periodClose.softClose/p2");
  });

  it("periode terbuka: Soft Close nonaktif dengan alasan gerbang bila putaran kedaluwarsa atau belum ada", () => {
    renderPage({
      selected: selectedPeriod({
        gate: { kind: "soft", ready: false, problem: "run_stale" },
      }),
    });

    expect(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.soft_close",
      }),
    ).toBeDisabled();
    expect(screen.getByTestId("gate-problem")).toHaveTextContent(
      "finances.periodClose.gate.soft.run_stale",
    );
  });

  it("periode terbuka tidak punya tombol Hard Close dan Buka Kembali", () => {
    renderPage();

    expect(
      screen.queryByRole("button", {
        name: "finances.periodClose.actions.hard_close",
      }),
    ).toBeNull();
    expect(
      screen.queryByRole("button", {
        name: "finances.periodClose.actions.reopen",
      }),
    ).toBeNull();
  });

  it("tanpa izin soft close: tombol Soft Close tersembunyi", () => {
    renderPage({ canSoftClose: false });

    expect(
      screen.queryByRole("button", {
        name: "finances.periodClose.actions.soft_close",
      }),
    ).toBeNull();
  });

  it("periode soft close: Hard Close hanya bagi pemegang kedua izin, dan Buka Kembali bagi izin reopen", () => {
    const soft = selectedPeriod({
      id: "p3",
      name: "2026-03",
      status: "soft_closed",
      gate: { kind: "hard", ready: true, problem: null },
    });
    const { unmount } = renderPage({ selected: soft });

    expect(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.hard_close",
      }),
    ).toBeEnabled();
    expect(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.reopen",
      }),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("button", {
        name: "finances.periodClose.actions.soft_close",
      }),
    ).toBeNull();
    unmount();

    renderPage({ selected: soft, canHardClose: false, canReopen: false });
    expect(
      screen.queryByRole("button", {
        name: "finances.periodClose.actions.hard_close",
      }),
    ).toBeNull();
    expect(
      screen.queryByRole("button", {
        name: "finances.periodClose.actions.reopen",
      }),
    ).toBeNull();
  });

  it("hard close dikirim lewat PUT hardClose dengan alasan", async () => {
    const user = userEvent.setup();
    renderPage({
      selected: selectedPeriod({
        id: "p3",
        status: "soft_closed",
        gate: { kind: "hard", ready: true, problem: null },
      }),
    });

    await user.click(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.hard_close",
      }),
    );
    await user.type(
      await screen.findByLabelText(
        "finances.periodClose.dialogs.hard_close.reason",
      ),
      "Final Maret",
    );
    await user.click(
      screen.getByRole("button", {
        name: "finances.periodClose.dialogs.hard_close.confirm",
      }),
    );

    expect(formSubmitMock).toHaveBeenCalledTimes(1);
    expect(formSubmitMock.mock.calls[0][1]).toBe("periodClose.hardClose/p3");
    expect(formSubmitMock.mock.calls[0][2]).toEqual({ reason: "Final Maret" });
  });

  it("Hard Close nonaktif dengan alasan gerbang bila ada blocking gagal", () => {
    renderPage({
      selected: selectedPeriod({
        id: "p3",
        status: "soft_closed",
        gate: { kind: "hard", ready: false, problem: "run_failed" },
      }),
    });

    expect(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.hard_close",
      }),
    ).toBeDisabled();
    expect(screen.getByTestId("gate-problem")).toHaveTextContent(
      "finances.periodClose.gate.hard.run_failed",
    );
  });

  it("periode hard close: hanya Buka Kembali; tanpa pemeriksaan, soft/hard close, atau override", () => {
    renderPage({
      selected: selectedPeriod({
        id: "p1",
        name: "2026-01",
        status: "hard_closed",
        gate: null,
      }),
    });

    expect(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.reopen",
      }),
    ).toBeInTheDocument();
    expect(
      screen.queryByRole("button", {
        name: "finances.periodClose.actions.run_checks",
      }),
    ).toBeNull();
    expect(
      screen.queryByRole("button", {
        name: "finances.periodClose.actions.soft_close",
      }),
    ).toBeNull();
    expect(
      screen.queryByRole("button", {
        name: "finances.periodClose.actions.hard_close",
      }),
    ).toBeNull();
    expect(screen.getByTestId("hard-closed-note")).toBeInTheDocument();
    expect(
      screen.queryByRole("button", {
        name: /finances\.periodClose\.actions\.override/,
      }),
    ).toBeNull();
  });

  it("buka kembali mewajibkan alasan sebelum dapat dikirim, lalu PUT reopen", async () => {
    const user = userEvent.setup();
    renderPage({
      selected: selectedPeriod({
        id: "p3",
        status: "soft_closed",
        gate: { kind: "hard", ready: true, problem: null },
      }),
    });

    await user.click(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.reopen",
      }),
    );
    const confirm = await screen.findByRole("button", {
      name: "finances.periodClose.dialogs.reopen.confirm",
    });
    const reason = screen.getByLabelText(
      "finances.periodClose.dialogs.reopen.reason",
    );
    expect(reason).toBeRequired();
    expect(reason).toHaveAttribute("maxlength", "1000");
    expect(confirm).toBeDisabled();

    await user.type(reason, "Koreksi pajak");
    expect(confirm).toBeEnabled();
    await user.click(confirm);

    expect(formSubmitMock.mock.calls[0][1]).toBe("periodClose.reopen/p3");
    expect(formSubmitMock.mock.calls[0][2]).toEqual({
      reason: "Koreksi pajak",
    });
  });

  it("menampilkan hasil putaran: status, pelaku, dan tiap pemeriksaan dengan tingkat dan status", () => {
    renderPage();

    expect(screen.getByTestId("run-status")).toHaveTextContent(
      "finances.periodClose.status.warn",
    );
    expect(screen.getByTestId("run-section")).toHaveTextContent("Rina");
    const items = screen.getAllByTestId("check-item");
    expect(items).toHaveLength(2);
    expect(items[0]).toHaveTextContent("Antrean posting");
    expect(items[0]).toHaveTextContent(
      "finances.periodClose.severity.blocking",
    );
    expect(items[0]).toHaveTextContent("finances.periodClose.status.pass");
    expect(items[1]).toHaveTextContent("3 dokumen belum disetujui.");
    expect(items[1]).toHaveTextContent("finances.periodClose.severity.warning");
  });

  it("tanpa putaran: pesan belum ada pemeriksaan", () => {
    renderPage({ selected: selectedPeriod({ run: null }) });

    expect(screen.getByTestId("run-none")).toHaveTextContent(
      "finances.periodClose.run.none",
    );
  });

  it("putaran kedaluwarsa: peringatan jalankan ulang dan override tersembunyi", () => {
    renderPage({
      selected: selectedPeriod({
        run: { ...selectedPeriod().run, stale: true },
        gate: { kind: "soft", ready: false, problem: "run_stale" },
      }),
    });

    expect(screen.getByTestId("stale-warning")).toHaveTextContent(
      "finances.periodClose.run.stale",
    );
    expect(
      screen.queryByRole("button", {
        name: /finances\.periodClose\.actions\.override/,
      }),
    ).toBeNull();
  });

  it("detail hanya hitungan dan id, petunjuk, dan tautan daftar penyebab", async () => {
    const user = userEvent.setup();
    renderPage({
      selected: selectedPeriod({
        run: {
          ...selectedPeriod().run,
          status: "fail",
          items: [
            item({
              check_key: "balance_projection",
              name: "Proyeksi saldo",
              status: "fail",
              message: "2 selisih.",
              details: { mismatches: 2, sample_ids: ["a1", "a2"] },
              links: [{ label: "Jurnal", url: "/journals" }],
              hint: "Jalankan pembangunan ulang saldo.",
            }),
          ],
        },
      }),
    });

    const entry = screen.getByTestId("check-item");
    expect(within(entry).getByTestId("check-hint")).toHaveTextContent(
      "Jalankan pembangunan ulang saldo.",
    );
    expect(within(entry).getByRole("link", { name: "Jurnal" })).toHaveAttribute(
      "href",
      "/journals",
    );

    await user.click(
      within(entry).getByText("finances.periodClose.checklist.details"),
    );
    expect(entry).toHaveTextContent("mismatches");
    expect(entry).toHaveTextContent("a1, a2");
  });

  it("override: tombol hanya pada warning yang belum di-override; dialog mewajibkan alasan dan mengirim id putaran dan kunci check", async () => {
    const user = userEvent.setup();
    renderPage();

    expect(
      screen.getAllByRole("button", {
        name: /finances\.periodClose\.actions\.override/,
      }),
    ).toHaveLength(1);

    await user.click(
      screen.getByRole("button", {
        name: /finances\.periodClose\.actions\.override/,
      }),
    );
    const confirm = await screen.findByRole("button", {
      name: "finances.periodClose.dialogs.override.confirm",
    });
    expect(confirm).toBeDisabled();

    await user.type(
      screen.getByLabelText("finances.periodClose.dialogs.override.reason"),
      "Dokumen akan disetujui bulan depan",
    );
    await user.click(confirm);

    expect(formSubmitMock).toHaveBeenCalledTimes(1);
    const [method, url, data] = formSubmitMock.mock.calls[0];
    expect(method).toBe("post");
    expect(url).toBe("periodClose.override/p2");
    expect(data).toEqual({
      reason: "Dokumen akan disetujui bulan depan",
      run_id: "run1",
      check_key: "pending_documents",
    });
  });

  it("tanpa izin override_close_warning: tidak ada tombol Override", () => {
    renderPage({ canOverride: false });

    expect(
      screen.queryByRole("button", {
        name: /finances\.periodClose\.actions\.override/,
      }),
    ).toBeNull();
  });

  it("blocking yang gagal tidak punya tombol Override, dan warning yang sudah di-override menampilkan catatannya", () => {
    renderPage({
      selected: selectedPeriod({
        run: {
          ...selectedPeriod().run,
          status: "fail",
          items: [
            item({ status: "fail", message: "1 posting tertunda." }),
            warning({
              overridden: true,
              override_reason: "Sudah dibahas",
              overridden_by: "Rina",
            }),
          ],
        },
      }),
    });

    expect(
      screen.queryByRole("button", {
        name: /finances\.periodClose\.actions\.override/,
      }),
    ).toBeNull();
    expect(screen.getByTestId("check-overridden")).toHaveTextContent(
      'finances.periodClose.checklist.overridden|{"user":"Rina","reason":"Sudah dibahas"}',
    );
  });

  it("riwayat transisi ditampilkan; alasan berisi markup tampil sebagai teks biasa", () => {
    const markup = '<img src="x" onerror="alert(1)">';
    const { container } = renderPage({
      selected: selectedPeriod({
        transitions: [
          {
            id: "t1",
            from: "open",
            to: "soft_closed",
            user: "Rina",
            reason: markup,
            created_at: "2026-03-01T02:00:00Z",
          },
        ],
      }),
    });

    const row = screen.getByTestId("transition-row");
    expect(row).toHaveTextContent("Rina");
    expect(row).toHaveTextContent(markup);
    expect(container.querySelector("img")).toBeNull();
  });

  it("tanpa transisi: pesan kosong riwayat", () => {
    renderPage();

    expect(screen.getByTestId("history-section")).toHaveTextContent(
      "finances.periodClose.history.empty",
    );
  });

  it("galat jalankan pemeriksaan (jeda/ kunci) tampil bila tidak ada dialog terbuka", () => {
    pageErrors = { run: "Pemeriksaan baru saja dijalankan." };
    renderPage();

    expect(screen.getByTestId("action-error")).toHaveTextContent(
      "Pemeriksaan baru saja dijalankan.",
    );
  });

  it("galat gerbang dari server tampil di dalam dialog soft close", async () => {
    formErrors = { status: "Ada pemeriksaan blocking yang gagal." };
    const user = userEvent.setup();
    renderPage();

    await user.click(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.soft_close",
      }),
    );

    const dialog = await screen.findByRole("dialog");
    await waitFor(() =>
      expect(
        within(dialog).getByText("Ada pemeriksaan blocking yang gagal."),
      ).toBeInTheDocument(),
    );
  });

  it("putaran tanpa finished_at: tampil sebagai belum selesai, bukan hasil, dan mengajak jalankan ulang", () => {
    const { container } = renderPage({
      selected: selectedPeriod({
        run: {
          id: "run9",
          status: null,
          started_at: "2026-03-01T01:00:00Z",
          finished_at: null,
          stale: false,
          triggered_by: "Rina",
          items: [],
        },
        gate: { kind: "soft", ready: false, problem: "needs_run" },
      }),
    });

    expect(screen.getByTestId("run-unfinished")).toHaveTextContent(
      "finances.periodClose.run.unfinished",
    );
    expect(screen.queryByTestId("run-status")).toBeNull();
    expect(screen.queryByTestId("check-item")).toBeNull();
    expect(container.textContent).not.toContain("status.null");
    expect(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.run_checks",
      }),
    ).toBeEnabled();
    expect(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.soft_close",
      }),
    ).toBeDisabled();
  });

  it("alasan gerbang hanya tampil bagi pengguna yang punya izin aksinya", () => {
    const blocked = selectedPeriod({
      gate: { kind: "soft", ready: false, problem: "run_failed" },
    });
    const { unmount } = renderPage({ selected: blocked, canSoftClose: false });
    expect(screen.queryByTestId("gate-problem")).toBeNull();
    unmount();

    const hard = selectedPeriod({
      id: "p3",
      status: "soft_closed",
      gate: { kind: "hard", ready: false, problem: "run_failed" },
    });
    const second = renderPage({ selected: hard, canHardClose: false });
    expect(screen.queryByTestId("gate-problem")).toBeNull();
    second.unmount();

    renderPage({ selected: blocked });
    expect(screen.getByTestId("gate-problem")).toBeInTheDocument();
  });

  it("urutan D-23: Tutup Sementara nonaktif dengan keterangan periode sebelumnya yang masih terbuka", () => {
    renderPage({
      selected: selectedPeriod({
        gate: {
          kind: "soft",
          ready: false,
          problem: "previous_period_open",
          previous: "2026-01",
        },
      }),
    });

    expect(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.soft_close",
      }),
    ).toBeDisabled();
    expect(screen.getByTestId("gate-problem")).toHaveTextContent(
      'finances.periodClose.gate.soft.previous_period_open|{"previous":"2026-01"}',
    );
  });

  it("hard close mewajibkan alasan: tombol kirim nonaktif sampai diisi", async () => {
    const user = userEvent.setup();
    renderPage({
      selected: selectedPeriod({
        id: "p3",
        status: "soft_closed",
        gate: { kind: "hard", ready: true, problem: null },
      }),
    });

    await user.click(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.hard_close",
      }),
    );
    const reason = await screen.findByLabelText(
      "finances.periodClose.dialogs.hard_close.reason",
    );
    const confirm = screen.getByRole("button", {
      name: "finances.periodClose.dialogs.hard_close.confirm",
    });
    expect(reason).toBeRequired();
    expect(confirm).toBeDisabled();

    await user.type(reason, "Final");
    expect(confirm).toBeEnabled();
  });

  it("tombol Jalankan Pemeriksaan: 429 dan 403 tampil inline lewat opsi per-visit yang mengembalikan false", async () => {
    const user = userEvent.setup();
    renderPage();

    await user.click(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.run_checks",
      }),
    );
    const { onHttpException } = routerPostMock.mock.calls[0][2];

    let result;
    act(() => {
      result = onHttpException({ status: 429 });
    });
    expect(result).toBe(false);
    expect(screen.getByTestId("http-error")).toHaveTextContent(
      "finances.periodClose.http.too_many",
    );

    act(() => {
      result = onHttpException({ status: 403 });
    });
    expect(result).toBe(false);
    expect(screen.getByTestId("http-error")).toHaveTextContent(
      "finances.periodClose.http.forbidden",
    );

    // Status lain dibiarkan ke penanganan bawaan (toast).
    act(() => {
      result = onHttpException({ status: 500 });
    });
    expect(result).toBeUndefined();
  });

  it("halaman tidak memasang listener global httpException: galat 403 dari visit lain (mis. tautan) tidak memunculkan pesan izin dicabut", () => {
    renderPage();

    expect(routerOnMock).not.toHaveBeenCalled();
    expect(screen.queryByTestId("http-error")).toBeNull();
  });

  it("galat 403/429 dari dialog tampil di dalam dialog, bukan di halaman di belakangnya", async () => {
    const user = userEvent.setup();
    renderPage();

    await user.click(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.soft_close",
      }),
    );
    const dialog = await screen.findByRole("dialog");
    await user.click(
      within(dialog).getByRole("button", {
        name: "finances.periodClose.dialogs.soft_close.confirm",
      }),
    );
    const { onHttpException } = formSubmitMock.mock.calls[0][3];

    let result;
    act(() => {
      result = onHttpException({ status: 403 });
    });
    expect(result).toBe(false);
    expect(within(dialog).getByTestId("dialog-http-error")).toHaveTextContent(
      "finances.periodClose.http.forbidden",
    );
    expect(screen.queryByTestId("http-error")).toBeNull();

    act(() => {
      onHttpException({ status: 429 });
    });
    expect(within(dialog).getByTestId("dialog-http-error")).toHaveTextContent(
      "finances.periodClose.http.too_many",
    );
    expect(screen.queryByTestId("http-error")).toBeNull();
  });

  it("tanpa izin aksi, gerbang tidak dikirim server (gate null): halaman tetap tampil tanpa alasan", () => {
    renderPage({
      selected: selectedPeriod({ gate: null }),
      canSoftClose: false,
    });

    expect(screen.queryByTestId("gate-problem")).toBeNull();
    expect(screen.getByTestId("run-section")).toBeInTheDocument();
  });

  it("galat putaran dan id putaran tampil di dialog override; galat halaman dibersihkan sesudah dialog ditutup", async () => {
    pageErrors = { run: "Putaran sudah tidak berlaku." };
    formErrors = {
      run: "Putaran sudah tidak berlaku.",
      run_id: "Id putaran tidak valid.",
    };
    const user = userEvent.setup();
    renderPage();

    // Dialog tertutup: galat halaman tampil.
    expect(screen.getByTestId("action-error")).toBeInTheDocument();

    await user.click(
      screen.getByRole("button", {
        name: /finances\.periodClose\.actions\.override/,
      }),
    );
    const dialog = await screen.findByRole("dialog");
    expect(
      within(dialog).getByText("Id putaran tidak valid."),
    ).toBeInTheDocument();
    expect(
      within(dialog).getByText("Putaran sudah tidak berlaku."),
    ).toBeInTheDocument();

    await user.click(
      within(dialog).getByRole("button", {
        name: "finances.periodClose.actions.cancel",
      }),
    );
    await waitFor(() => expect(screen.queryByRole("dialog")).toBeNull());
    expect(screen.queryByTestId("action-error")).toBeNull();
  });

  it("kolom alasan terhubung ke wilayah galat lewat aria-describedby", async () => {
    formErrors = { reason: "Alasan wajib diisi." };
    const user = userEvent.setup();
    renderPage({
      selected: selectedPeriod({
        id: "p3",
        status: "soft_closed",
        gate: { kind: "hard", ready: true, problem: null },
      }),
    });

    await user.click(
      screen.getByRole("button", {
        name: "finances.periodClose.actions.reopen",
      }),
    );
    const reason = await screen.findByLabelText(
      "finances.periodClose.dialogs.reopen.reason",
    );
    expect(reason).toHaveAttribute("aria-invalid", "true");
    expect(reason).toHaveAccessibleDescription("Alasan wajib diisi.");
  });
});
