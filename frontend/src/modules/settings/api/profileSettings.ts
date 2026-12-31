import api from "../../../api"
import type User from "../../auth/types"

interface UserProfileUpdateResponse {
  data: User
  message: string
}

interface UserPasswordUpdateResponse {
  message: string
}

const updateUserName = async (name: string): Promise<UserProfileUpdateResponse> =>
  api
    .patch("api/user/profile/name", {
      json: {
        name,
      },
    })
    .json<UserProfileUpdateResponse>()

const updateUserEmail = async (email: string, currentPassword: string): Promise<UserProfileUpdateResponse> =>
  api
    .patch("api/user/profile/email", {
      json: {
        email,
        current_password: currentPassword,
      },
    })
    .json<UserProfileUpdateResponse>()

const updateNotifications = async (translationQaEmails: boolean): Promise<UserProfileUpdateResponse> =>
  api
    .patch("api/user/profile/notifications", { json: { translation_qa_emails: translationQaEmails } })
    .json<UserProfileUpdateResponse>()

const updateUserPassword = async (
  currentPassword: string,
  password: string,
  passwordConfirmation: string,
): Promise<UserPasswordUpdateResponse> =>
  api
    .put("api/user/profile/password", {
      json: {
        current_password: currentPassword,
        password,
        password_confirmation: passwordConfirmation,
      },
    })
    .json<UserPasswordUpdateResponse>()

export type { UserPasswordUpdateResponse, UserProfileUpdateResponse }
export { updateNotifications, updateUserEmail, updateUserName, updateUserPassword }
