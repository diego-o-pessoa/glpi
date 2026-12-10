using System;
using System.Collections.Generic;
using System.IO;
using System.Security.Cryptography;
using System.Text;
using System.Web.Script.Serialization;

namespace AtivaAtendimento
{
    /// <summary>
    /// Login guardado: os cookies da sessao do GLPI (criptografados com a conta do
    /// Windows, DPAPI) e a marca de que a pessoa ja entrou. Ao abrir o programa a
    /// sessao e reaproveitada; se o GLPI ja a encerrou, o login da Microsoft roda
    /// sozinho (a conta da Microsoft fica guardada no navegador interno).
    /// </summary>
    internal static class SavedLogin
    {
        internal sealed class Item
        {
            public string name { get; set; } = "";
            public string value { get; set; } = "";
            public string domain { get; set; } = "";
            public string path { get; set; } = "/";
            public bool secure { get; set; }
        }

        private static string File_ => Path.Combine(Settings.DataDir, "sessao.dat");

        public static bool Exists => File.Exists(File_);

        public static void Save(List<Item> items)
        {
            try
            {
                Directory.CreateDirectory(Settings.DataDir);
                var raw = Encoding.UTF8.GetBytes(new JavaScriptSerializer().Serialize(items));
                File.WriteAllBytes(File_, ProtectedData.Protect(raw, null, DataProtectionScope.CurrentUser));
            }
            catch (Exception ex)
            {
                Log.Write("Login: nao guardei a sessao: " + ex.Message);
            }
        }

        public static List<Item> Load()
        {
            try
            {
                if (!File.Exists(File_)) return new List<Item>();
                var raw = ProtectedData.Unprotect(File.ReadAllBytes(File_), null, DataProtectionScope.CurrentUser);
                return new JavaScriptSerializer().Deserialize<List<Item>>(Encoding.UTF8.GetString(raw)) ?? new List<Item>();
            }
            catch
            {
                return new List<Item>();
            }
        }

        public static void Clear()
        {
            try { if (File.Exists(File_)) File.Delete(File_); } catch { }
        }
    }
}
