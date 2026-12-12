import "./echo";

import axios from "axios";
import { withBranchHeader } from "./lib/branchHeader";
window.axios = axios;

window.axios.defaults.headers.common["X-Requested-With"] = "XMLHttpRequest";

// Permintaan ubah data lewat axios membawa cabang yang tampil (tab basi ditolak server, SEC-10).
window.axios.interceptors.request.use((config) => {
  config.headers = {
    ...config.headers,
    ...withBranchHeader(config.method, {}),
  };
  return config;
});
