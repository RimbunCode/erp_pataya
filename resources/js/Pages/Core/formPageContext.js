import { createContext } from "react";

// Dipisah dari FormPage agar komponen dasar (checkbox) tidak ikut memuat seluruh FormPage (REP-10).
export const FormPageContext = createContext();
