import { createContext, useContext } from "react";

// Dipisah dari FormPage agar komponen dasar (checkbox, FormInput) tidak ikut memuat seluruh FormPage (REP-10).
export const FormPageContext = createContext();
export const FormPageMetaContext = createContext();
export const useFormPageMeta = () => useContext(FormPageMetaContext);
