import { createCn } from "cn/config";

/**
 * Class merging (clsx + tailwind-merge semantics) aware of the extra APIShield font-size
 * tokens `text-2xs` and `text-dense` from tokens.css, so they are not mistaken for colours.
 */
export const cn = createCn({
  extend: {
    theme: {
      text: ["2xs", "dense"],
    },
  },
});
