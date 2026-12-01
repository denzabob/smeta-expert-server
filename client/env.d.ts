/// <reference types="vite/client" />

interface ImportMetaEnv {
  readonly VITE_ENABLE_DEV_VISUAL_AUTH?: string
  readonly VITE_CRYPTO_PILOT_ENABLED?: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
