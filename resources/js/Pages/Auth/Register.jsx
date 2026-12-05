import { CardContent, CardHeader, CardTitle } from "@/Components/ui/card";
import { Head, useForm } from "@inertiajs/react";

import { Button } from "@/Components/ui/button";
import { CardDescription } from "@/Components/ui/card";
import GuestLayout from "@/Layouts/GuestLayout";
import { Input } from "@/Components/ui/input";
import InputError from "@/Components/InputError";
import { Label } from "@/Components/ui/label";
import Link from "@/Components/Link";
import PasswordChecker from "@/Components/PasswordChecker";
import PasswordInput from "@/Components/PasswordInput";
import { Skeleton } from "@/Components/ui/skeleton";
import ToggleTheme from "@/Components/ToggleTheme";
import { useLaravelReactI18n } from "laravel-react-i18n";
import { useState } from "react";

// Aktivasi akun undangan; hanya dibuka lewat tautan bertanda tangan di email undangan.
export default function Register({ name = "", email = "", submitUrl }) {
  const { t, loading } = useLaravelReactI18n();
  const route = window.route;
  const { data, setData, post, processing, errors, reset } = useForm({
    name,
    username: "",
    password: "",
    password_confirmation: "",
  });

  const submit = (e) => {
    e.preventDefault();

    post(submitUrl, {
      onFinish: () => reset("password", "password_confirmation"),
    });
  };
  const [isVisible, setIsVisible] = useState(false);
  return (
    <GuestLayout>
      <Head title="Register" />
      <CardHeader>
        <div className="flex items-center justify-between gap-x-4">
          <div className="flex flex-col gap-y-2">
            <CardTitle className="text-xl">
              {loading ? (
                <Skeleton className="w-52 h-7" />
              ) : (
                t("auth.register.title")
              )}
            </CardTitle>
            <CardDescription>
              {loading ? (
                <Skeleton className="w-full h-7" />
              ) : (
                t("auth.register.description")
              )}
            </CardDescription>
          </div>
          <ToggleTheme className="size-4" />
        </div>
      </CardHeader>
      <CardContent className="pt-0!">
        <form onSubmit={submit}>
          <div className="grid gap-6">
            <div className="grid gap-6">
              <div className="grid gap-2">
                <Label htmlFor="name">
                  {loading ? (
                    <Skeleton className="w-52 h-7" />
                  ) : (
                    t("auth.register.name")
                  )}
                </Label>
                <Input
                  isFocused={true}
                  id="name"
                  type="text"
                  name="name"
                  autoComplete="name"
                  value={data.name}
                  onChange={(e) => setData("name", e.target.value)}
                  required
                />
                <InputError message={errors.name} className="mt-2" />
              </div>
              <div className="grid gap-2">
                <Label htmlFor="username">
                  {loading ? (
                    <Skeleton className="w-52 h-7" />
                  ) : (
                    t("auth.register.username")
                  )}
                </Label>
                <Input
                  id="username"
                  type="text"
                  name="username"
                  autoComplete="username"
                  value={data.username}
                  onChange={(e) => setData("username", e.target.value)}
                  required
                />
                <InputError message={errors.username} className="mt-2" />
              </div>
              <div className="grid gap-2">
                <Label htmlFor="email">
                  {loading ? (
                    <Skeleton className="w-52 h-7" />
                  ) : (
                    t("auth.register.email")
                  )}
                </Label>
                <Input
                  id="email"
                  type="email"
                  name="email"
                  autoComplete="email"
                  value={email}
                  readOnly
                  disabled
                />
              </div>
              <div className="grid gap-2">
                <Label htmlFor="password">
                  {loading ? (
                    <Skeleton className="w-52 h-7" />
                  ) : (
                    t("auth.register.password")
                  )}
                </Label>
                <PasswordInput
                  id="password"
                  type={isVisible ? "text" : "password"}
                  name="password"
                  autoComplete="password"
                  value={data.password}
                  onChange={(e) => setData("password", e.target.value)}
                  required
                  visible={isVisible}
                  onVisibleChange={setIsVisible}
                />
                <InputError message={errors.password} className="" />
                <PasswordChecker password={data.password} />
              </div>
              <div className="grid gap-2">
                <Label htmlFor="password_confirmation">
                  {loading ? (
                    <Skeleton className="w-52 h-7" />
                  ) : (
                    t("auth.register.confirm_password")
                  )}
                </Label>
                <PasswordInput
                  id="password_confirmation"
                  type={isVisible ? "text" : "password"}
                  name="password_confirmation"
                  autoComplete="password_confirmation"
                  value={data.password_confirmation}
                  onChange={(e) =>
                    setData("password_confirmation", e.target.value)
                  }
                  required
                  visible={isVisible}
                  onVisibleChange={setIsVisible}
                />
                <InputError
                  message={errors.password_confirmation}
                  className="mt-2"
                />
              </div>
              <Button type="submit" className="w-full" disabled={processing}>
                {loading ? (
                  <Skeleton className="w-52 h-7" />
                ) : (
                  t("auth.register.button")
                )}
              </Button>
            </div>
            {loading ? (
              <Skeleton className="mx-auto w-44 h-7" />
            ) : (
              <div className="text-sm text-center">
                {t("auth.register.login")}{" "}
                <Link
                  href={route("login")}
                  className="underline underline-offset-4"
                >
                  {t("auth.register.loginLink")}
                </Link>
              </div>
            )}
          </div>
        </form>
      </CardContent>
    </GuestLayout>
  );
}
