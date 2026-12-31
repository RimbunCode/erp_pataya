import { describe, expect, it } from "vitest";
import { templateRejectionMessage } from "./templateSaveError";

describe("templateRejectionMessage", () => {
  it("mengambil pesan dari respons 422", () => {
    expect(
      templateRejectionMessage('{"errors":{"html":["ditolak: script"]}}'),
    ).toBe("ditolak: script");
  });

  it.each([undefined, "<html>500</html>", '{"message":"x"}', new Error("x")])(
    "null untuk galat lain (%s)",
    (error) => {
      expect(templateRejectionMessage(error)).toBeNull();
    },
  );
});
