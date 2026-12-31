import { definePreset } from "@primeuix/themes"
import Aura from "@primeuix/themes/aura"

const neutralTag = { background: "{surface.800}", color: "{surface.200}" }
const attentionTag = { background: "color-mix(in srgb, {orange.500}, transparent 86%)", color: "{orange.400}" }
const dangerTag = { background: "color-mix(in srgb, {red.500}, transparent 86%)", color: "{red.400}" }

const notice = (color: string, background: string, borderColor: string) => ({
  background,
  borderColor,
  color,
  shadow: "none",
  closeButton: { hoverBackground: "{surface.700}", focusRing: { color, shadow: "none" } },
})
const neutralNotice = notice("{surface.100}", "{surface.800}", "{surface.600}")
const attentionNotice = notice(
  "{orange.400}",
  "color-mix(in srgb, {orange.500} 9%, {surface.950})",
  "color-mix(in srgb, {orange.500} 35%, {surface.950})",
)
const dangerNotice = notice(
  "{red.400}",
  "color-mix(in srgb, {red.500} 9%, {surface.950})",
  "color-mix(in srgb, {red.500} 35%, {surface.950})",
)

/**
 * Black and white admin theme. Orange marks what needs attention and red marks failures or
 * destructive actions. Success and info stay neutral so those two colors keep their meaning.
 */
export default definePreset(Aura, {
  primitive: {
    borderRadius: { xs: "2px", sm: "3px", md: "4px", lg: "4px", xl: "6px" },
    orange: { 400: "#ff8f4a", 500: "#f76b15" },
    red: { 400: "#ff7b7e", 500: "#ff6467" },
  },
  semantic: {
    primary: {
      50: "{neutral.50}",
      100: "{neutral.100}",
      200: "{neutral.200}",
      300: "{neutral.300}",
      400: "{neutral.400}",
      500: "{neutral.500}",
      600: "{neutral.600}",
      700: "{neutral.700}",
      800: "{neutral.800}",
      900: "{neutral.900}",
      950: "{neutral.950}",
    },
    formField: { paddingX: "0.875rem", paddingY: "0.625rem" },
    list: { option: { padding: "0.625rem 0.75rem" } },
    overlay: { modal: { padding: "1.5rem" } },
    colorScheme: {
      dark: {
        surface: {
          0: "#ffffff",
          50: "#f7f7f7",
          100: "#eeeeee",
          200: "#d4d4d4",
          300: "#b8b8b8",
          400: "#a0a0a0",
          500: "#6e6e6e",
          600: "#3a3a3a",
          700: "#272727",
          800: "#1f1f1f",
          900: "#171717",
          950: "#0b0b0b",
        },
        primary: {
          color: "#ffffff",
          contrastColor: "{surface.950}",
          hoverColor: "{surface.200}",
          activeColor: "{surface.300}",
        },
        highlight: {
          background: "{surface.700}",
          focusBackground: "{surface.600}",
          color: "#ffffff",
          focusColor: "#ffffff",
        },
        text: { color: "{surface.100}", hoverColor: "#ffffff", mutedColor: "{surface.400}" },
        formField: { background: "{surface.950}", disabledBackground: "{surface.900}", focusBorderColor: "{surface.300}" },
        content: { background: "{surface.950}", hoverBackground: "{surface.800}", borderColor: "{surface.700}" },
        overlay: {
          select: { background: "{surface.900}", borderColor: "{surface.600}" },
          popover: { background: "{surface.900}", borderColor: "{surface.600}" },
          modal: { background: "#111111", borderColor: "{surface.600}" },
        },
      },
    },
  },
  components: {
    button: {
      root: { roundedBorderRadius: "{content.border.radius}" },
      colorScheme: {
        dark: {
          root: {
            secondary: {
              background: "{surface.800}",
              hoverBackground: "{surface.700}",
              activeBackground: "{surface.600}",
              borderColor: "{surface.600}",
              hoverBorderColor: "{surface.500}",
              activeBorderColor: "{surface.500}",
              color: "{surface.100}",
              hoverColor: "#ffffff",
              activeColor: "#ffffff",
            },
          },
          outlined: {
            primary: { hoverBackground: "{surface.800}", activeBackground: "{surface.700}", borderColor: "{surface.600}" },
            secondary: {
              hoverBackground: "{surface.800}",
              activeBackground: "{surface.700}",
              borderColor: "{surface.600}",
              color: "{surface.100}",
            },
          },
          text: {
            primary: { hoverBackground: "{surface.800}", activeBackground: "{surface.700}" },
            secondary: { hoverBackground: "{surface.800}", activeBackground: "{surface.700}", color: "{surface.300}" },
          },
        },
      },
    },
    datatable: {
      headerCell: { padding: "0.875rem 1.25rem", color: "{text.muted.color}", selectedBackground: "transparent" },
      columnTitle: { fontWeight: "400" },
      bodyCell: { padding: "1.125rem 1.25rem" },
      colorScheme: { dark: { root: { borderColor: "{content.border.color}" } } },
    },
    dialog: {
      header: { padding: "1rem 1.5rem" },
      title: { fontSize: "1.0625rem", fontWeight: "500" },
      content: { padding: "1.5rem" },
      footer: { padding: "1rem 1.5rem" },
    },
    drawer: { root: { background: "{surface.900}", borderColor: "{surface.700}" } },
    message: {
      text: { fontSize: "0.9375rem", fontWeight: "400" },
      content: { padding: "0.75rem 1rem", gap: "0.75rem" },
      colorScheme: {
        dark: {
          info: neutralNotice,
          success: neutralNotice,
          secondary: neutralNotice,
          warn: attentionNotice,
          error: dangerNotice,
        },
      },
    },
    paginator: { root: { padding: "0.875rem 1.25rem" }, navButton: { borderRadius: "{content.border.radius}" } },
    progressspinner: {
      colorScheme: {
        dark: {
          root: {
            colorOne: "{surface.200}",
            colorTwo: "{surface.400}",
            colorThree: "{surface.200}",
            colorFour: "{surface.400}",
          },
        },
      },
    },
    tabs: {
      tab: { padding: "1.125rem 1.5rem", fontWeight: "500" },
      activeBar: { height: "2px" },
    },
    tag: {
      root: { fontSize: "0.8125rem", fontWeight: "400", padding: "0.1875rem 0.5rem" },
      colorScheme: {
        dark: {
          primary: neutralTag,
          secondary: neutralTag,
          success: neutralTag,
          info: neutralTag,
          contrast: neutralTag,
          warn: attentionTag,
          danger: dangerTag,
        },
      },
    },
    toast: {
      colorScheme: {
        dark: {
          info: neutralNotice,
          success: neutralNotice,
          secondary: neutralNotice,
          warn: attentionNotice,
          error: dangerNotice,
        },
      },
    },
    togglebutton: {
      content: { padding: "0.375rem 0.875rem" },
      colorScheme: {
        dark: {
          root: {
            background: "{surface.900}",
            checkedBackground: "{surface.900}",
            hoverBackground: "{surface.900}",
            borderColor: "{surface.700}",
            checkedBorderColor: "{surface.700}",
          },
          content: { checkedBackground: "{surface.700}" },
        },
      },
    },
  },
})
