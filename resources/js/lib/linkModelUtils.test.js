import { describe, it, expect, vi } from "vitest";
import {
  validate,
  convertTemplateLink,
  sourceValue,
  parseSourceValue,
  buildSources,
} from "./linkModelUtils";

describe("validate -- banyak model", () => {
  it("true jika thisModel termasuk salah satu dari array model", () => {
    expect(validate({ thisModel: "B" }, ["A", "B"])).toBe(true);
  });

  it("false jika thisModel di luar array model", () => {
    expect(validate({ thisModel: "C" }, ["A", "B"])).toBe(false);
  });

  it("array kosong = skip validasi", () => {
    expect(validate({ thisModel: "C" }, [])).toBe(true);
  });
});

describe("sourceValue / parseSourceValue", () => {
  it("sourceValue selalu string berprefiks indeks sumber", () => {
    expect(sourceValue(1, 7)).toBe("1:7");
    expect(sourceValue(0, "abc")).toBe("0:abc");
  });

  it("id sama di sumber berbeda menghasilkan nilai berbeda", () => {
    expect(sourceValue(0, 5)).not.toBe(sourceValue(1, 5));
  });

  it("parseSourceValue memulihkan indeks dan id (id bisa mengandung ':')", () => {
    expect(parseSourceValue("2:abc:def")).toEqual({ index: 2, id: "abc:def" });
  });

  it("parseSourceValue null untuk nilai non-sumber", () => {
    expect(parseSourceValue("__linkmodel_add__")).toBeNull();
    expect(parseSourceValue(undefined)).toBeNull();
    expect(parseSourceValue("x:1")).toBeNull();
  });
});

describe("buildSources", () => {
  const MAIN = "App\\Main";
  const SUB = "App\\Sub";

  it("tanpa subModels: satu sumber main, tak dibungkus", () => {
    const sources = buildSources({ model: MAIN });
    expect(sources).toHaveLength(1);
    expect(sources[0]).toMatchObject({
      index: 0,
      model: MAIN,
      isMain: true,
      wrapped: false,
    });
  });

  it("mainLabel -> main dibungkus", () => {
    const [main] = buildSources({ model: MAIN, mainLabel: "Main Label" });
    expect(main).toMatchObject({ wrapped: true, label: "Main Label" });
  });

  it("sub selalu dibungkus dan membawa config-nya", () => {
    const sub = { model: SUB, label: "Lainnya", filters: { a: 1 } };
    const sources = buildSources({ model: MAIN, subModels: [sub] });
    expect(sources).toHaveLength(2);
    expect(sources[1]).toMatchObject({
      index: 1,
      model: SUB,
      isMain: false,
      wrapped: true,
      label: "Lainnya",
    });
    expect(sources[1].config).toBe(sub);
  });

  it("sub tanpa model atau tanpa label diabaikan dengan peringatan", () => {
    const warn = vi.fn();
    const sources = buildSources(
      {
        model: MAIN,
        subModels: [
          { label: "x" },
          { model: SUB },
          { model: SUB, label: "ok" },
        ],
      },
      warn,
    );
    expect(sources.map((s) => s.model)).toEqual([MAIN, SUB]);
    expect(warn).toHaveBeenCalledTimes(2);
  });

  it("model duplikat (sama dgn main / antar sub) diabaikan dengan peringatan", () => {
    const warn = vi.fn();
    const sources = buildSources(
      {
        model: MAIN,
        subModels: [
          { model: MAIN, label: "dup main" },
          { model: SUB, label: "a" },
          { model: SUB, label: "dup sub" },
        ],
      },
      warn,
    );
    expect(sources.map((s) => s.label)).toEqual([undefined, "a"]);
    expect(warn).toHaveBeenCalledTimes(2);
  });
});

describe("validate", () => {
  it("true jika thisModel cocok dengan model", () => {
    expect(validate({ thisModel: "User" }, "User")).toBe(true);
  });

  it("false jika thisModel tidak cocok", () => {
    expect(validate({ thisModel: "User" }, "Role")).toBe(false);
  });

  it("true (skip validasi) jika value atau model falsy", () => {
    expect(validate(null, "User")).toBe(true);
    expect(validate({ thisModel: "User" }, null)).toBe(true);
  });
});

describe("convertTemplateLink", () => {
  it("tanggal JSON ditampilkan tanpa jam", () => {
    expect(
      convertTemplateLink({
        templateLink: ":as_of_date",
        as_of_date: "2026-12-31T00:00:00.000000Z",
      }),
    ).toBe("2026-12-31");
  });

  it("waktu selain tengah malam tidak dipotong menjadi tanggal", () => {
    expect(
      convertTemplateLink({
        templateLink: ":acted_at",
        acted_at: "2026-12-31T17:30:00.000000Z",
      }),
    ).toBe("2026-12-31T17:30:00.000000Z");
  });

  it("return string kosong jika value falsy", () => {
    expect(convertTemplateLink(null)).toBe("");
    expect(convertTemplateLink(undefined)).toBe("");
  });

  it("mengekstrak plain text sebelum tag pertama (pola: teks lalu tag)", () => {
    // Pola nyata templateLink di codebase (mis. User::templateLink() -> ':name')
    // umumnya diawali placeholder/teks, bukan langsung tag HTML.
    const value = {
      templateLink: "Hello World<br>",
    };
    expect(convertTemplateLink(value)).toBe("Hello World");
  });

  it("mengutamakan konten <title> jika ada", () => {
    const value = {
      templateLink: "<title>My Title</title><p>Body text</p>",
    };
    expect(convertTemplateLink(value)).toBe("My Title");
  });

  it("return string kosong jika templateLink diawali tag tanpa <title>", () => {
    // ^[^<]+ tidak match jika karakter pertama sudah '<' — bukan bug, regex
    // ini didesain menangkap teks SEBELUM tag pertama, bukan strip semua tag.
    const value = {
      templateLink: "<p>Hello World</p>",
    };
    expect(convertTemplateLink(value)).toBe("");
  });

  it("mengganti placeholder :field dengan nilai dari value", () => {
    const value = {
      templateLink: "Halo :name",
      name: "Budi",
    };
    expect(convertTemplateLink(value)).toBe("Halo Budi");
  });

  it("hasil plain text (bukan asObject, tanpa search) di-unescape kembali ke karakter asli", () => {
    // Branch ini dipakai sbg plain text (value input search, sorting, diff) -- bukan
    // lewat dangerouslySetInnerHTML -- jadi harus keluar sbg teks asli, bukan entity HTML.
    // Regresi: "Seals & Gaskets" pernah tampil literal sbg "Seals &amp; Gaskets".
    const value = {
      templateLink: ":name",
      name: "Seals & Gaskets",
    };
    expect(convertTemplateLink(value)).toBe("Seals & Gaskets");
  });

  it("resolve nested object, escape saat substitusi lalu unescape balik di output plain text", () => {
    const value = {
      templateLink: ":customer",
      customer: { name: "<script>alert(1)</script>" },
    };
    // Escaping tetap terjadi saat substitusi ke template HTML (mencegah tag asing
    // menembus struktur template), tapi hasil akhir plain text dikembalikan ke teks asli.
    expect(convertTemplateLink(value)).toBe("<script>alert(1)</script>");
  });

  it("highlight kata pencarian dengan <mark> saat search diberikan", () => {
    const value = {
      templateLink: "Halo Budi",
    };
    const result = convertTemplateLink(value, "Budi");
    expect(result).toContain('<mark class="bg-yellow-500">Budi</mark>');
  });

  it("tidak highlight teks di dalam tag HTML", () => {
    const value = {
      templateLink: '<p class="Budi">Halo Budi</p>',
    };
    const result = convertTemplateLink(value, "Budi");
    // class="Budi" di attribute tidak boleh ikut ter-wrap <mark>
    expect(result).toContain('class="Budi"');
    expect(result).toContain('<mark class="bg-yellow-500">Budi</mark>');
  });

  it("asObject=true tidak strip ke plain text meski search kosong", () => {
    // Semua caller di codebase memberi search="" (bukan null/undefined) saat
    // asObject=true — lihat LinkModel.jsx, InputBarcode.jsx.
    const value = {
      templateLink: "<title>My Title</title><p>Body</p>",
    };
    const result = convertTemplateLink(value, "", true);
    expect(result).not.toContain("<title>");
    expect(result).toContain("Body");
  });

  describe("token kondisional :cond ? :whenTrue | :whenFalse", () => {
    // SalesOrderItem/InternalOrderItem butuh render Asset atau ItemVariant
    // tergantung baris itu isi asset_id atau item_id (mutually exclusive).
    // `|` pemisah whenTrue/whenFalse -- tanpanya ":asset:item" berdempet.
    it("render token whenTrue jika cond truthy", () => {
      const value = {
        templateLink: ":asset_id ? :asset | :item",
        asset_id: "01ASSET",
        asset: "Forklift #1",
        item: "Should not appear",
      };
      expect(convertTemplateLink(value)).toBe("Forklift #1");
    });

    it("render token whenFalse jika cond null/falsy", () => {
      const value = {
        templateLink: ":asset_id ? :asset | :item",
        asset_id: null,
        asset: null,
        item: "Kertas A4",
      };
      expect(convertTemplateLink(value)).toBe("Kertas A4");
    });

    it("rekursi ke templateLink nested milik cabang yang menang", () => {
      // Membuktikan resolusi ternary murni textual (":asset_id ? :asset | :item" ->
      // ":asset") lalu tetap lewat jalur rekursi templateLink biasa yang sudah ada --
      // tak perlu logic baru utk nested object.
      const value = {
        templateLink: ":asset_id ? :asset | :item",
        asset_id: "01ASSET",
        asset: {
          templateLink: ":code - :asset_name",
          code: "AST-01",
          asset_name: "Forklift",
        },
      };
      expect(convertTemplateLink(value)).toBe("AST-01 - Forklift");
    });

    it("template tanpa token kondisional tidak terpengaruh (regresi)", () => {
      const value = { templateLink: ":name", name: "Tetap normal" };
      expect(convertTemplateLink(value)).toBe("Tetap normal");
    });

    it("nested via kurung -- pilih cabang whenFalse yang mengandung ternary lagi", () => {
      // Nama field 2+ karakter -- field 1 karakter tak match regex substitusi
      // token biasa (`\w[\w.]+` butuh min 2 char), quirk lama tak terkait nesting.
      const value = {
        templateLink: ":c1 ? :aa | (:c2 ? :bb | :cc)",
        c1: null,
        c2: "truthy",
        aa: "A",
        bb: "B",
        cc: "C",
      };
      expect(convertTemplateLink(value)).toBe("B");
    });

    it("nested via kurung -- cabang whenFalse dalam gugur ke fallback-nya sendiri", () => {
      const value = {
        templateLink: ":c1 ? :aa | (:c2 ? :bb | :cc)",
        c1: null,
        c2: null,
        aa: "A",
        bb: "B",
        cc: "C",
      };
      expect(convertTemplateLink(value)).toBe("C");
    });

    it("nested via kurung -- cabang whenTrue luar menang, nested tak dievaluasi", () => {
      const value = {
        templateLink: ":c1 ? :aa | (:c2 ? :bb | :cc)",
        c1: "truthy",
        aa: "A",
        // c2/bb/cc sengaja tak diisi -- tak boleh dievaluasi sama sekali
      };
      expect(convertTemplateLink(value)).toBe("A");
    });

    it("tanpa kurung, ternary rangkap tidak didukung (fallback tampil apa adanya)", () => {
      // Dibuktikan di diskusi: satu regex/parser datar salah baca ":c2" sbg value
      // literal, bukan kondisi ternary lain. Tanpa "()" eksplisit, ini BUKAN
      // dianggap ternary valid di posisi luar -- balik jadi teks mentah.
      const value = {
        templateLink: ":c1 ? :aa | :c2 ? :bb | :cc",
        c1: null,
        c2: "truthy",
        aa: "A",
        bb: "B",
        cc: "C",
      };
      const result = convertTemplateLink(value);
      expect(result).not.toBe("B");
    });
  });
});
