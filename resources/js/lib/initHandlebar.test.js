import { describe, it, expect, beforeEach } from "vitest";
import Handlebars from "handlebars";
import { initHandlebar } from "./initHandlebar";

const t = (key) => `TR:${key}`;

const render = (template, data) => Handlebars.compile(template)(data);

beforeEach(() => {
  initHandlebar(t);
});

describe("helper: relation", () => {
  it("memanggil convertTemplateLink pada payload", () => {
    const result = render("{{relation payload}}", {
      payload: { templateLink: "Halo :name", name: "Budi" },
    });
    expect(result).toBe("Halo Budi");
  });
});

describe("helper: each", () => {
  it("menyediakan @first, @last, dan @index seperti each bawaan", () => {
    const result = render(
      "{{#each rows}}{{#if @first}}[{{this.tax}}]{{/if}}{{@index}}{{this.idx}}{{#if @last}}.{{/if}}{{@root.lang}};{{/each}}",
      { lang: "id", rows: [{ tax: "PPN" }, { tax: "X" }] },
    );
    expect(result).toBe("[PPN]01id;12.id;");
  });
});

describe("helper: companyDetail", () => {
  // PrintPreview.jsx (halaman cetak) mengirim konteks ber-kunci `company`,
  // PreviewModal.jsx (editor) mengirim `preferences`. Helper harus menerima
  // keduanya: pernah terjadi halaman cetak melempar TypeError sementara
  // pratinjau editor tampil benar.
  it("membaca kunci company (konteks halaman cetak)", () => {
    const result = render('{{companyDetail "company_name"}}', {
      company: { company_name: "PT Contoh" },
    });
    expect(result).toBe("PT Contoh");
  });

  it("membaca kunci preferences (konteks editor)", () => {
    const result = render('{{companyDetail "company_name"}}', {
      preferences: { company_name: "PT Contoh" },
    });
    expect(result).toBe("PT Contoh");
  });

  it("mendahulukan company saat keduanya terkirim", () => {
    const result = render('{{companyDetail "company_name"}}', {
      company: { company_name: "Dari company" },
      preferences: { company_name: "Dari preferences" },
    });
    expect(result).toBe("Dari company");
  });

  it("menghasilkan string kosong, bukan melempar, tanpa data preference", () => {
    expect(() => render('{{companyDetail "company_name"}}', {})).not.toThrow();
    expect(render('{{companyDetail "company_name"}}', {})).toBe("");
  });

  it("menghasilkan string kosong untuk kunci yang tidak ada", () => {
    const result = render('{{companyDetail "tidak_ada"}}', {
      company: { company_name: "PT Contoh" },
    });
    expect(result).toBe("");
  });
});

describe("helper: trans (legacy)", () => {
  it("menerjemahkan payload string via t()", () => {
    expect(render("{{trans key}}", { key: "core.hello" })).toBe(
      "TR:core.hello",
    );
  });

  it("fallback title -> t(titleTrans) -> name untuk payload object", () => {
    expect(render("{{trans payload}}", { payload: { title: "Judul" } })).toBe(
      "Judul",
    );
    expect(
      render("{{trans payload}}", { payload: { titleTrans: "x.y" } }),
    ).toBe("TR:x.y");
  });

  it("fallback ke name TERGANTUNG t(undefined) falsy (lihat catatan)", () => {
    // CATATAN: trans() di source ini adalah `payload?.title || trans(payload?.titleTrans) || payload?.name`.
    // Fallback ke `name` HANYA tercapai jika trans(undefined) bernilai falsy.
    // Translator asli (laravel-react-i18n .t()) TIDAK terdokumentasi eksplisit
    // untuk key=undefined — jika suatu saat ia mengembalikan string truthy utk
    // undefined (mis. "undefined"), fallback ke `name` tidak akan pernah tercapai
    // di production. Test ini pakai translator palsu yang falsy utk undefined,
    // agar behavior fallback-nya sendiri (bukan translator-nya) yang teruji.
    const tFalsyOnUndefined = (key) =>
      key === undefined ? undefined : `TR:${key}`;
    initHandlebar(tFalsyOnUndefined);
    expect(
      render("{{trans payload}}", { payload: { name: "field_name" } }),
    ).toBe("field_name");
  });
});

describe("helper: formatDate", () => {
  it("format tanggal sesuai token DD/MM/YYYY", () => {
    const result = render('{{formatDate date "DD/MM/YYYY"}}', {
      date: "2026-03-15",
    });
    expect(result).toBe("15/03/2026");
  });

  it("return kosong untuk value null/kosong", () => {
    expect(render('{{formatDate date "DD/MM/YYYY"}}', { date: null })).toBe("");
  });

  // formatData() di halaman cetak sudah mengubah kolom datetime menjadi teks
  // lokal sebelum masuk helper; locale "id" menulis jam bertitik ("12.05.03").
  it("membaca datetime berformat locale id (jam bertitik)", () => {
    const result = render('{{formatDate date "DD-MM-YYYY"}}', {
      date: "18 Oktober 2026 pukul 12.05.03",
    });
    expect(result).toBe("18-10-2026");
  });

  it("membaca datetime berformat locale en", () => {
    const result = render('{{formatDate date "DD-MM-YYYY"}}', {
      date: "October 18th, 2026 at 12:05:03 PM",
    });
    expect(result).toBe("18-10-2026");
  });

  it("return pesan error jika format parameter bukan string", () => {
    const result = render("{{formatDate date 123}}", { date: "2026-01-01" });
    expect(result).toContain("[formatDate: format parameter must be a string]");
  });
});

describe("helper: formatCurrency", () => {
  it("format angka dengan simbol currency yang dikenal", () => {
    const result = render('{{formatCurrency amount "IDR"}}', {
      amount: 15000,
    });
    expect(result).toBe("Rp 15.000,00");
  });

  it("pakai kode currency sebagai simbol jika tidak dikenal", () => {
    const result = render('{{formatCurrency amount "XYZ"}}', {
      amount: 1000,
    });
    expect(result).toContain("XYZ");
  });

  it("return kosong untuk value null/kosong", () => {
    expect(render('{{formatCurrency amount "IDR"}}', { amount: null })).toBe(
      "",
    );
  });

  it("return pesan error jika currency parameter kosong", () => {
    const result = render('{{formatCurrency amount ""}}', { amount: 100 });
    expect(result).toContain("[formatCurrency: currency parameter must be");
  });
});

describe("helper: formatNumber", () => {
  it("format angka dengan jumlah desimal tertentu", () => {
    expect(render("{{formatNumber value 2}}", { value: 1234.5 })).toBe(
      "1.234,50",
    );
  });

  it("return pesan error jika decimals bukan integer", () => {
    const result = render("{{formatNumber value decimals}}", {
      value: 100,
      decimals: "abc",
    });
    expect(result).toContain(
      "[formatNumber: decimals parameter must be an integer]",
    );
  });
});

describe("helper: uppercase", () => {
  it("mengubah teks menjadi uppercase", () => {
    expect(render("{{uppercase value}}", { value: "halo" })).toBe("HALO");
  });

  it("return pesan error jika value bukan string", () => {
    const result = render("{{uppercase value}}", { value: 123 });
    expect(result).toContain("[uppercase: value must be a string]");
  });
});

describe("helper aritmatika: multiply/subtract/add/divide", () => {
  it("multiply mengalikan dua nilai", () => {
    expect(render("{{multiply a b}}", { a: 3, b: 4 })).toBe("12");
  });

  it("membaca nilai yang sudah diformat menurut bahasa templat", () => {
    expect(
      render("{{multiply a b}}", { lang: "id", a: "2,5", b: "Rp 10.000" }),
    ).toBe("25000");
    expect(render("{{divide a b}}", { lang: "en", a: "1,000", b: "2.5" })).toBe(
      "400",
    );
  });

  it("multiply return 0 untuk nilai non-numeric", () => {
    expect(render("{{multiply a b}}", { a: "x", b: 4 })).toBe("0");
  });

  it("subtract mengurangi nilai kedua dari nilai pertama", () => {
    expect(render("{{subtract a b}}", { a: 10, b: 3 })).toBe("7");
  });

  it("add menjumlahkan dua nilai", () => {
    expect(render("{{add a b}}", { a: 5, b: 7 })).toBe("12");
  });

  it("divide membagi nilai pertama dengan nilai kedua", () => {
    expect(render("{{divide a b}}", { a: 10, b: 4 })).toBe("2.5");
  });

  it("divide return 0 jika pembagi 0", () => {
    expect(render("{{divide a b}}", { a: 10, b: 0 })).toBe("0");
  });
});

describe("helper: label (unified)", () => {
  it("resolve label dari DataTableColumns via resolveLabel", () => {
    const result = render("{{label path}}", {
      path: "doc.customer_name",
      modelDoc: "SalesOrder",
      columns: {
        SalesOrder: {
          customer_name: { title: "Nama Pelanggan" },
        },
      },
    });
    expect(result).toBe("Nama Pelanggan");
  });

  it("return null jika path bukan string", () => {
    const result = render("{{label path}}", { path: 123 });
    expect(result).toBe("");
  });
});

describe("helper: approvalSignature", () => {
  const approver = {
    image: "data:image/png;base64,APP",
    name: "Penyetuju",
    date: "1 Januari 2026",
    hasSignature: true,
  };
  const creator = {
    image: "data:image/png;base64,CRE",
    name: "Pembuat",
    date: null,
    hasSignature: true,
  };

  it("tanpa role memakai penandatangan final (regresi)", () => {
    const html = render("{{{approvalSignature showName=true}}}", {
      approvalSignature: approver,
      creatorSignature: creator,
    });
    expect(html).toContain("APP");
    expect(html).toContain("Penyetuju");
    expect(html).not.toContain("Pembuat");
  });

  it('role="approver" sama dengan tanpa role', () => {
    const data = { approvalSignature: approver, creatorSignature: creator };
    expect(
      render('{{{approvalSignature role="approver" showName=true}}}', data),
    ).toBe(render("{{{approvalSignature showName=true}}}", data));
  });

  it('role="creator" memakai pembuat dokumen tanpa tanggal', () => {
    const html = render(
      '{{{approvalSignature role="creator" showName=true showDate=true}}}',
      { approvalSignature: approver, creatorSignature: creator },
    );
    expect(html).toContain("CRE");
    expect(html).toContain("Pembuat");
    expect(html).not.toContain("Penyetuju");
    expect(html).not.toContain("Januari");
  });

  it('role="creator" kosong bila dokumen tidak punya pembuat', () => {
    expect(
      render('{{{approvalSignature role="creator" showName=true}}}', {
        approvalSignature: approver,
      }),
    ).toBe("");
  });

  it('role="creator" pada data contoh memakai placeholder pembuat', () => {
    const html = render(
      '{{{approvalSignature role="creator" showName=true showDate=true}}}',
      { isExample: true },
    );
    expect(html).toContain("Contoh Pembuat");
    expect(html).not.toContain("Januari");
  });
});

describe("helper: formatNumber/formatCurrency mengikuti bahasa template", () => {
  // W5D-1: nilai sudah diformat formatData() menurut bahasa template; "22,200" (en) bukan 22,2.
  it("membaca dan menulis angka gaya Inggris pada template en", () => {
    const data = { lang: "en", total: "22,200", qty: "1.125" };
    expect(render('{{formatCurrency total "IDR"}}', data)).toBe("Rp 22,200.00");
    expect(render("{{formatNumber qty 3}}", data)).toBe("1.125");
  });

  it("tetap membaca koma sebagai desimal pada template id", () => {
    const data = { lang: "id", qty: "1,125", total: "22.200" };
    expect(render("{{formatNumber qty 3}}", data)).toBe("1,125");
    expect(render("{{formatNumber total 0}}", data)).toBe("22.200");
  });
});

describe("formatDate atas tanggal hasil formatData", () => {
  it.each([
    ["31 Desember 2026 08:00", "id"],
    ["31 December 2026 08:00", "en"],
  ])("membaca %s", (value, lang) => {
    const render = Handlebars.compile('{{formatDate at "DD-MM-YYYY"}}');

    expect(render({ at: value, lang })).toBe("31-12-2026");
  });
});
